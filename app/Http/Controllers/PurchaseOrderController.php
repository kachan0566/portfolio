<?php

namespace App\Http\Controllers;

use App\Http\Requests\PatchPurchaseArrivalRequest;
use App\Http\Requests\StorePurchaseOrderRequest;
use App\Http\Requests\UpdatePurchaseOrderRequest;
use App\Models\Master\Greige;
use App\Models\Recipe\GreigeRecipe;
use App\Models\Order\Order;
use App\Models\Purchase\GreigeProductionStart;
use App\Models\Purchase\PurchaseOrder;
use App\Models\Purchase\PurchaseOrderLine;
use App\Models\Master\ShipTo;
use App\Models\Master\Supplier;
use App\Services\Inventory\GreigeDyeInput;
use App\Services\Purchase\GreigeProductionStartRegistrar;
use App\Services\Purchase\PurchaseOrderShowData;
use App\Support\Core\BusinessDate;
use App\Support\Core\DemoData;
use App\Support\Inventory\GreigeInventory;
use App\Support\Inventory\GreigeSupply;
use App\Support\Master\ListSearch;
use App\Support\Master\MasterCatalog;
use App\Support\Purchase\GreigeProductionProgress;
use App\Support\Purchase\PurchaseOrderDisplay;
use App\Support\Purchase\PurchaseOrderLineDisplay;
use App\Support\Purchase\PurchaseOrderStages;
use App\Support\Purchase\PurchaseOrderStatus;
use App\Support\Purchase\PurchaseOrderType;
use App\Support\Qty\QtyHelper;
use App\Support\Yarn\YarnInventory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * 糸・生機・製品の発注登録、表示、更新、削除を処理する。
 */
class PurchaseOrderController extends Controller
{
    /**
     * 発注一覧を検索・絞り込みし、不足フラグを付与して表示する。
     *
     * 生機の工程／進捗は、行に載っている決まり役 forLine の名前で残す。ここで計算しない。
     * 下書き・キャンセル済みは発注状態が先で、進捗名では残さない。
     *
     * @param  Request  $request  一覧の検索クエリ
     * @return View  purchases.index
     */
    public function index(Request $request): View
    {
        $search = ListSearch::params($request);
        $statusOptions = PurchaseOrderDisplay::purchaseIndexFilterOptions();

        $purchases = ListSearch::filter(
            DemoData::purchaseOrderIndexRows()->map(fn ($po) => $this->enrichPurchaseLine($po)),
            $search,
            [
                'date_field' => 'eta',
                'status_field' => 'stage',
                'status_resolver' => fn ($item, $status) => $this->indexStatusMatches($item, $status),
            ]
        );

        return view('purchases.index', [
            'purchases' => $purchases,
            'search' => $search,
            'statusOptions' => $statusOptions,
        ]);
    }

    /**
     * 発注詳細（明細・入荷・糸／生機不足）を表示する。
     *
     * 生機の「生産開始」を出すかは、決まり役 canOpenStart の結果だけを見る。
     * 生機の数量と進捗名は決まり役の結果を渡す。足し算はこのメソッドに書かない。
     *
     * @param  int  $purchase  発注の内部 ID
     * @return View  purchases.show
     */
    public function show(int $purchase): View
    {
        $purchase = $this->enrichPurchase($this->findPurchase($purchase));

        $yarnShortages = [];
        $greigeShortage = null;

        if ($purchase->type === PurchaseOrderType::GREIGE) {
            $yarnShortages = YarnInventory::shortageMessages(
                $this->greigeMaterialShortageRequirements($purchase),
                (int) $purchase->id
            );
        }

        if ($purchase->type === PurchaseOrderType::PRODUCT) {
            $greigeShortage = GreigeSupply::shortageTan(
                (int) $purchase->product_id,
                (float) ($purchase->qty_tan ?? 0),
                (int) $purchase->id
            );
        }

        $poModel = PurchaseOrder::query()
            ->with([
                'lines.material',
                'lines.greige',
                'lines.product.greige',
            ])
            ->find($purchase->id);

        $isGreige = $poModel !== null && $purchase->type === PurchaseOrderType::GREIGE;
        $orderLines = $poModel !== null
            ? PurchaseOrderShowData::orderLines($poModel)
            : [];
        $receivingBySku = $poModel !== null
            ? PurchaseOrderShowData::receivingBySku($poModel)
            : [];
        $receivedDetailRows = $poModel !== null
            ? PurchaseOrderShowData::receivedDetailRows($poModel)
            : [];
        $canOpenStart = $isGreige
            && GreigeProductionProgress::canOpenStart($poModel);
        $greigeOrderProgress = $isGreige
            ? GreigeProductionProgress::forOrder($poModel)
            : null;
        $greigeLineProgress = $isGreige
            ? $this->greigeProductionStatusLines($poModel)
            : [];
        $isProduct = $purchase->type === PurchaseOrderType::PRODUCT;
        $product = $isProduct
            ? MasterCatalog::findProduct((int) $purchase->product_id)
            : null;
        $greige = match ($purchase->type) {
            PurchaseOrderType::GREIGE => MasterCatalog::findGreige((string) ($purchase->greige_sku ?? $purchase->sku)),
            PurchaseOrderType::PRODUCT => MasterCatalog::findGreigeByProductId((int) $purchase->product_id),
            default => null,
        };
        $greigeStock = $isProduct
            ? GreigeInventory::forPurchase($purchase->id)
            : null;

        return view('purchases.show', [
            'purchase' => $purchase,
            'canOpenStart' => $canOpenStart,
            'greigeOrderProgress' => $greigeOrderProgress,
            'greigeLineProgress' => $greigeLineProgress,
            'orderLines' => $orderLines,
            'receivingBySku' => $receivingBySku,
            'receivedDetailRows' => $receivedDetailRows,
            'product' => $product,
            'greige' => $greige,
            'greigeStock' => $greigeStock,
            'yarnShortages' => $yarnShortages,
            'greigeShortage' => $greigeShortage,
        ]);
    }

    /**
     * 種別・受注起点などに応じた発注新規登録フォームを表示する。
     *
     * @param  Request  $request  type・order_id・qty などのクエリ
     * @return View  purchases.create
     */
    public function create(Request $request): View
    {
        $type = (string) $request->query('type', PurchaseOrderType::PRODUCT);
        if (! in_array($type, PurchaseOrderType::all(), true)) {
            $type = PurchaseOrderType::PRODUCT;
        }

        $sourceOrder = null;
        if ($request->filled('order_id')) {
            $sourceOrder = Order::findForDisplay((int) $request->query('order_id'));
            if ($sourceOrder) {
                $type = PurchaseOrderType::PRODUCT;
            }
        }

        $greigeRecipes = DemoData::greigeRecipeData();
        $greigeMeta = MasterCatalog::greiges()
            ->filter(fn ($g) => GreigeRecipe::existsForSku($g->sku))
            ->mapWithKeys(fn ($g) => [
                $g->sku => [
                    'meters_per_tan' => $g->meters_per_tan,
                    'name' => $g->name,
                    'loss_rate' => DemoData::greigeLossRate($g->sku),
                    'lines' => $greigeRecipes[$g->sku]['lines'] ?? [],
                ],
            ]);

        $productMeta = MasterCatalog::products()->mapWithKeys(fn ($p) => [
            $p->id => [
                'sku' => $p->sku,
                'meters_per_tan' => $p->meters_per_tan,
                'greige_sku' => $p->greige_sku,
            ],
        ]);

        return view('purchases.create', [
            'type' => $type,
            'suppliers' => Supplier::forPurchaseType($type),
            'shipTos' => ShipTo::forPurchaseType($type),
            'yarnMaterials' => MasterCatalog::yarnMaterials(),
            'greiges' => MasterCatalog::greiges()->filter(fn ($g) => GreigeRecipe::existsForSku($g->sku))->values(),
            'products' => MasterCatalog::products(),
            'sourceOrder' => $sourceOrder,
            'suggestedMeters' => $request->filled('qty') ? (int) $request->query('qty') : null,
            'greigeMetaJson' => $greigeMeta->toJson(JSON_UNESCAPED_UNICODE),
            'productMetaJson' => $productMeta->toJson(JSON_UNESCAPED_UNICODE),
            'defaultDate' => BusinessDate::today(),
        ]);
    }

    /**
     * 検証済み発注明細を登録し、詳細画面へリダイレクトする。
     *
     * @param  StorePurchaseOrderRequest  $request  発注種別・明細・下書き／発注の保存区分
     * @return RedirectResponse  purchases.show
     */
    public function store(StorePurchaseOrderRequest $request): RedirectResponse
    {
        $type = (string) $request->input('type');
        $status = $request->input('save_action') === 'draft'
            ? PurchaseOrderStatus::DRAFT
            : PurchaseOrderStatus::ORDERED;

        $lines = $request->normalizedLines();

        if ($type === PurchaseOrderType::GREIGE) {
            $totalMeters = round((float) collect($lines)->sum(fn ($line) => (float) ($line['qty_meters'] ?? 0)), 2);
            $requirements = [];
            foreach ($lines as $line) {
                foreach (DemoData::greigeYarnRequirements($line['greige_sku'], (float) $line['qty_meters']) as $req) {
                    $requirements[] = $req;
                }
            }
            if (! YarnInventory::canFulfill($requirements)) {
                return back()->withInput()->withErrors([
                    'lines' => '糸が不足しているため保存できません。'.implode(' ', YarnInventory::shortageMessages($requirements)),
                ]);
            }
            unset($totalMeters);
        }

        if ($type === PurchaseOrderType::PRODUCT) {
            foreach ($lines as $index => $line) {
                $msg = GreigeSupply::shortageTan(
                    (int) $line['product_id'],
                    (float) $line['qty_tan'],
                    null
                );
                if ($msg !== null) {
                    return back()->withInput()->withErrors(["lines.{$index}.product_qty_tan" => $msg]);
                }
            }
        }

        $purchase = DB::transaction(function () use ($request, $lines, $type, $status) {
            $po = PurchaseOrder::query()->create([
                'code' => $this->generateCode($type),
                'type' => $type,
                'status' => $status,
                'supplier_id' => (int) $request->input('supplier_id'),
                'ship_to_id' => (int) $request->input('ship_to_id'),
                'order_id' => $request->filled('order_id') ? (int) $request->input('order_id') : null,
                'order_date' => $request->input('order_date'),
                'due_date' => $request->input('due_date'),
            ]);

            foreach ($lines as $index => $line) {
                $lineNo = $index + 1;

                if ($type === PurchaseOrderType::YARN) {
                    PurchaseOrderLine::query()->create([
                        'purchase_order_id' => $po->id,
                        'line_no' => $lineNo,
                        'material_id' => $line['material_id'],
                        'qty_kg' => $line['qty_kg'],
                        'received_qty_kg' => 0,
                    ]);
                } elseif ($type === PurchaseOrderType::GREIGE) {
                    $greige = Greige::query()->where('sku', $line['greige_sku'])->firstOrFail();
                    PurchaseOrderLine::query()->create([
                        'purchase_order_id' => $po->id,
                        'line_no' => $lineNo,
                        'greige_id' => $greige->id,
                        'qty_tan' => QtyHelper::roundTan((float) $line['qty_tan']),
                        'meters_per_tan' => $line['meters_per_tan'],
                        'qty_meters' => $line['qty_meters'],
                        'received_qty_tan' => 0,
                        'received_qty_m' => 0,
                        'finish_date' => $request->input('due_date'),
                    ]);
                } else {
                    PurchaseOrderLine::query()->create([
                        'purchase_order_id' => $po->id,
                        'line_no' => $lineNo,
                        'product_id' => $line['product_id'],
                        'qty_tan' => QtyHelper::roundTan((float) $line['qty_tan']),
                        'qty_meters' => $line['qty_meters'],
                        'received_qty_tan' => 0,
                        'received_qty_m' => 0,
                    ]);
                }
            }

            return $po;
        });

        if ($type === PurchaseOrderType::GREIGE) {
            $requirements = [];
            foreach ($lines as $line) {
                foreach (DemoData::greigeYarnRequirements($line['greige_sku'], (float) $line['qty_meters']) as $req) {
                    $requirements[] = $req;
                }
            }
            YarnInventory::setAllocationsForGreigePo(
                $purchase->id,
                YarnInventory::buildAllocationLines($purchase->id, $requirements, $status)
            );
        }

        $label = PurchaseOrderStatus::label($type, $status);
        $lineCount = count($lines);

        return redirect()->route('purchases.show', $purchase->id)
            ->with('success', "発注 {$purchase->code} を{$label}で登録しました。（明細 {$lineCount} 行）");
    }

    /**
     * 発注編集フォーム（状態・工程・明細行）を表示する。
     *
     * 生機は工程と状態を手で選ばせない。状態は読み取り専用（下書き／発注済）で出し、
     * 下書きなら正式化ボタン、開始実績が無ければ取消ボタンを出す。糸・製品は今どおり。
     *
     * @param  int  $purchase  発注の内部 ID
     * @return View  purchases.edit
     */
    public function edit(int $purchase): View
    {
        $purchase = $this->enrichPurchase($this->findPurchase($purchase));
        $type = $purchase->type;
        $isGreige = $type === PurchaseOrderType::GREIGE;

        $poModel = PurchaseOrder::query()
            ->with([
                'lines.material',
                'lines.greige',
                'lines.product.greige',
            ])
            ->find($purchase->id);

        $lineStageRows = [];
        if (! $isGreige && $poModel !== null) {
            foreach ($poModel->lines->sortBy('line_no') as $line) {
                $lineStageRows[] = [
                    'id' => $line->id,
                    'line_no' => $line->line_no,
                    'sku' => $line->skuLabel(),
                    'stage_editable' => PurchaseOrderLineDisplay::manualStageEditable($poModel, $line),
                    'manual_stage' => (string) ($line->stage ?? ''),
                    'current_stage' => PurchaseOrderLineDisplay::label($poModel, $line),
                ];
            }
        }

        $statusDisplay = '';
        $showConfirmButton = false;
        $showCancelButton = false;
        $manualStageEditable = false;
        $manualStageOptions = [];
        $lineStageOptions = [];

        if ($isGreige) {
            $statusDisplay = $this->greigeEditStatusDisplay((string) $purchase->status);
            $showConfirmButton = (string) $purchase->status === PurchaseOrderStatus::DRAFT;
            $showCancelButton = ! $this->greigeHasStart((int) $purchase->id);
        } else {
            $manualStageEditable = PurchaseOrderDisplay::manualStageEditable($purchase);
            $manualStageOptions = PurchaseOrderStages::manualOptionsFor($type);
            $lineStageOptions = $manualStageOptions;
        }

        return view('purchases.edit', [
            'purchase' => $purchase,
            'suppliers' => Supplier::forPurchaseType($type),
            'shipTos' => ShipTo::forPurchaseType($type),
            'statuses' => PurchaseOrderStatus::labelsFor($type),
            'isGreige' => $isGreige,
            'statusDisplay' => $statusDisplay,
            'showConfirmButton' => $showConfirmButton,
            'showCancelButton' => $showCancelButton,
            'manualStageEditable' => $manualStageEditable,
            'manualStage' => (string) ($poModel?->primaryLine()?->stage ?? ''),
            'manualStageOptions' => $manualStageOptions,
            'lineStageRows' => $lineStageRows,
            'lineStageOptions' => $lineStageOptions,
        ]);
    }

    /**
     * 発注ヘッダ・状態・工程を更新し、詳細画面へリダイレクトする。
     *
     * 生機は開始後なら付随だけ書き、禁止項目があれば全体を書かない。
     * 下書きの正式化は開始せず、引当も作り直さない。糸・製品は今どおり。
     *
     * @param  UpdatePurchaseOrderRequest  $request  編集済み発注入力
     * @param  int  $purchase  更新対象の発注 ID
     * @return RedirectResponse  purchases.show（検証エラー時は戻る）
     */
    public function update(UpdatePurchaseOrderRequest $request, int $purchase): RedirectResponse
    {
        $target = $this->findPurchase($purchase);
        $type = $target->type ?? PurchaseOrderType::PRODUCT;
        if ($type === PurchaseOrderType::GREIGE) {
            return $this->saveGreigeEdit($request, $purchase, $target);
        }

        $model = PurchaseOrder::query()->findOrFail($purchase);
        $newStatus = (string) $request->input('status');
        if (! in_array($newStatus, PurchaseOrderStatus::keysFor($type), true)) {
            return back()->withInput()->withErrors(['status' => '無効な状態です。']);
        }

        if ($type === PurchaseOrderType::PRODUCT
            && in_array($newStatus, [PurchaseOrderStatus::ORDERED, PurchaseOrderStatus::PARTIAL], true)) {
            $msg = GreigeSupply::shortageTan(
                (int) $target->product_id,
                (float) ($target->qty_tan ?? 0),
                $purchase
            );
            if ($msg !== null) {
                return back()->withInput()->withErrors(['status' => $msg]);
            }
        }

        $model->update([
            'supplier_id' => (int) $request->input('supplier_id'),
            'ship_to_id' => (int) $request->input('ship_to_id'),
            'order_date' => $request->input('order_date'),
            'due_date' => $request->input('due_date'),
            'status' => $newStatus,
            'arrival_memo' => (string) $request->input('arrival_memo', ''),
        ]);

        if ($type === PurchaseOrderType::PRODUCT) {
            $received = PurchaseOrder::receivedQtyFor($purchase, $target);
            if ($received <= 0 && $request->has('stage')) {
                $line = $model->primaryLine();
                if ($line !== null) {
                    $stageValue = $request->input('stage');
                    $error = GreigeDyeInput::applyLineStageChange(
                        $line,
                        $stageValue !== null && $stageValue !== ''
                            ? (string) $stageValue
                            : null
                    );
                    if ($error !== null) {
                        return back()->withInput()->withErrors(['stage' => $error]);
                    }
                }
            }
            if ($request->filled('finish_date')) {
                $model->primaryLine()?->update(['finish_date' => $request->input('finish_date')]);
            }
            $this->syncLineStages($model, $request, PurchaseOrderType::PRODUCT);
        }

        return redirect()->route('purchases.show', $purchase)
            ->with('success', '発注を更新しました。');
    }

    /**
     * 一覧から入荷予定日・メモを部分更新し、一覧へ戻る。
     *
     * 処理の流れ:
     * 1. 発注の行を止める
     * 2. 入荷予定日とメモだけ書く。糸引当は触らない
     * 3. 糸は日付を納期へ、生機・製品は代表明細の入荷予定日へ書く
     *
     * @param  PatchPurchaseArrivalRequest  $request  expected_arrival_date・arrival_memo・検索クエリの維持用パラメータ
     * @param  int  $purchase  発注の内部 ID
     * @return RedirectResponse  purchases.index
     */
    public function patchArrival(PatchPurchaseArrivalRequest $request, int $purchase): RedirectResponse
    {
        $this->findPurchase($purchase);

        try {
            return DB::transaction(function () use ($request, $purchase) {
                $model = PurchaseOrder::query()->lockForUpdate()->findOrFail($purchase);
                $type = (string) $model->type;
                $date = $request->validated('expected_arrival_date');
                $date = $date !== null && $date !== '' ? (string) $date : null;

                $model->update([
                    'arrival_memo' => (string) ($request->validated('arrival_memo') ?? ''),
                    'due_date' => $date !== null && $type === PurchaseOrderType::YARN
                        ? $date
                        : $model->due_date,
                ]);

                if ($date !== null && in_array($type, [PurchaseOrderType::PRODUCT, PurchaseOrderType::GREIGE], true)) {
                    $model->primaryLine()?->update(['finish_date' => $date]);
                }

                $redirectParams = array_filter(
                    $request->only(ListSearch::PARAMS),
                    fn ($value) => $value !== null && $value !== ''
                );

                return redirect()->route('purchases.index', $redirectParams)
                    ->with('success', "発注 {$model->code} の入荷予定を更新しました。");
            });
        } catch (HttpException|ModelNotFoundException|ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            return back()->with('error', '保存できませんでした。内容は変わっていません。');
        }
    }

    /**
     * 発注をキャンセル状態にし、種別に応じた在庫・染投入を戻す。
     *
     * 処理の流れ:
     * 1. 発注の行を止める
     * 2. 生機かつ開始実績があれば、引当も状態も変えない
     * 3. それ以外は今どおり取り消す（生機は対象の引当だけ解除する）
     *
     * @param  int  $purchase  発注の内部 ID
     * @return RedirectResponse  成功なら一覧。開始後の生機なら元の画面へ戻る
     */
    public function destroy(int $purchase): RedirectResponse
    {
        $this->findPurchase($purchase);

        try {
            return DB::transaction(function () use ($purchase) {
                $model = PurchaseOrder::query()->lockForUpdate()->findOrFail($purchase);
                $type = (string) $model->type;

                if ($type === PurchaseOrderType::GREIGE && $this->greigeHasStart($purchase)) {
                    return $this->rejectGreigeCancelUnchanged();
                }

                if ($type === PurchaseOrderType::GREIGE) {
                    YarnInventory::releaseGreigePo($purchase);
                }
                if ($type === PurchaseOrderType::PRODUCT) {
                    GreigeDyeInput::revertPurchaseOrder($purchase);
                }

                $model->update([
                    'status' => PurchaseOrderStatus::CANCELLED,
                ]);

                return redirect()->route('purchases.index')
                    ->with('success', '発注をキャンセルしました。');
            });
        } catch (HttpException|ModelNotFoundException $e) {
            throw $e;
        } catch (Throwable $e) {
            return back()->with('error', 'キャンセルできませんでした。内容は変わっていません。');
        }
    }

    /**
     * デモデータから発注行を取得し、無ければ 404 にする。
     *
     * @param  int  $id  発注の内部 ID
     * @return object  一覧・詳細用の発注表示行
     */
    private function findPurchase(int $id): object
    {
        return DemoData::purchaseOrders()->firstWhere('id', $id) ?? abort(404);
    }

    /**
     * 発注種別に応じた PO コード（年月＋連番）を採番する。
     *
     * @param  string  $type  PurchaseOrderType の値
     * @return string  新規発注コード
     */
    private function generateCode(string $type): string
    {
        $prefix = match ($type) {
            PurchaseOrderType::YARN => 'PO-Y-',
            PurchaseOrderType::GREIGE => 'PO-G-',
            default => 'PO-P-',
        };
        $ym = str_replace('-', '', BusinessDate::currentYm());
        $seq = PurchaseOrder::query()->where('type', $type)->count() + 1;

        return $prefix.$ym.'-'.str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
    }

    /**
     * 詳細用発注に糸／生機の material_shortage フラグを付与する。
     *
     * @param  object  $po  発注表示行
     * @return object  material_shortage を追加した $po
     */
    private function enrichPurchase(object $po): object
    {
        $po->material_shortage = match ($po->type ?? '') {
            PurchaseOrderType::GREIGE => ! YarnInventory::canFulfill(
                $this->greigeMaterialShortageRequirements($po),
                (int) $po->id
            ),
            PurchaseOrderType::PRODUCT => ! GreigeSupply::canFulfillProductTan(
                (int) ($po->product_id ?? 0),
                (float) ($po->qty_tan ?? 0),
                (int) $po->id
            ),
            default => false,
        };

        return $po;
    }

    /**
     * 一覧行用発注に material_shortage フラグを付与する。
     *
     * @param  object  $po  一覧の発注行
     * @return object  material_shortage を追加した $po
     */
    private function enrichPurchaseLine(object $po): object
    {
        $po->material_shortage = match ($po->type ?? '') {
            PurchaseOrderType::GREIGE => ! YarnInventory::canFulfill(
                $this->greigeMaterialShortageRequirements($po),
                (int) $po->id
            ),
            PurchaseOrderType::PRODUCT => ! GreigeSupply::canFulfillProductTan(
                (int) ($po->product_id ?? 0),
                (float) ($po->qty_tan ?? 0),
                (int) $po->id
            ),
            default => false,
        };

        return $po;
    }

    /**
     * 一覧の工程／進捗検索で、この行を残すかを返す。
     *
     * 処理の流れ:
     * 1. 生機の下書きは「下書き」だけ。進捗名では残さない
     * 2. 生機のキャンセル済みは「キャンセル」だけ。進捗名では残さない
     * 3. それ以外の生機は、行に載っている forLine の生産進捗または入荷進捗が選んだ言葉と一致するとき残す
     * 4. 糸・製品は今どおり工程ラベル（stage）
     *
     * @param  object  $item  一覧1行。生機は production_progress と receiving_progress を持つ
     * @param  string  $status  検索で選んだ言葉
     * @return bool  残すとき true
     */
    private function indexStatusMatches(object $item, string $status): bool
    {
        if (($item->type ?? '') === PurchaseOrderType::GREIGE) {
            $orderStatus = (string) ($item->status ?? '');
            if ($orderStatus === PurchaseOrderStatus::DRAFT) {
                return $status === PurchaseOrderStages::LABEL_DRAFT;
            }
            if ($orderStatus === PurchaseOrderStatus::CANCELLED) {
                return $status === PurchaseOrderStages::LABEL_CANCELLED;
            }

            return ($item->production_progress ?? '') === $status
                || ($item->receiving_progress ?? '') === $status;
        }

        return ($item->stage ?? '') === $status;
    }

    /**
     * 生機の材料不足判定に使う、未開始分の必要糸量を返す。
     *
     * 処理の流れ:
     * 1. 表示行の発注 ID から発注を読む。無ければ空
     * 2. 一覧行なら purchase_order_line_id を渡し、その明細の未開始分だけを見る
     * 3. 本体の yarnRequirementsForUnstarted に任せる。DemoData は使わない
     *
     * @param  object  $po  詳細または一覧の表示行。id と任意で purchase_order_line_id を持つ
     * @return list<object{material_id: int, required_kg: float}>  未開始分の必要kg。出せなければ空
     */
    private function greigeMaterialShortageRequirements(object $po): array
    {
        $order = PurchaseOrder::query()->with('lines')->find((int) $po->id);
        if ($order === null) {
            return [];
        }

        $lineId = isset($po->purchase_order_line_id) ? (int) $po->purchase_order_line_id : null;

        return (new GreigeProductionStartRegistrar)->yarnRequirementsForUnstarted($order, $lineId);
    }

    /**
     * 発注詳細の生産状況に出す明細行を、決まり役から集める。
     *
     * 処理の流れ:
     * 1. 明細を行番号順にする
     * 2. 各明細で forLine を呼ぶ（発注・未生産・生産中・入荷済み・進捗名）
     * 3. 品番は生機マスタの sku。数量の足し算はしない
     *
     * @param  PurchaseOrder  $order  生機発注。明細と生機マスタを読む
     * @return list<array{
     *     sku: string,
     *     qty_tan: float,
     *     started_qty_tan: float,
     *     unstarted_qty_tan: float,
     *     in_progress_qty_tan: float,
     *     received_qty_tan: float,
     *     production_progress: string,
     *     receiving_progress: string
     * }> 画面の行。並びは発注の明細順
     */
    private function greigeProductionStatusLines(PurchaseOrder $order): array
    {
        $rows = [];
        foreach ($order->lines->sortBy('line_no') as $line) {
            $qty = GreigeProductionProgress::forLine($line);
            $rows[] = [
                'sku' => (string) ($line->greige?->sku ?? ''),
                'qty_tan' => $qty['qty_tan'],
                'started_qty_tan' => $qty['started_qty_tan'],
                'unstarted_qty_tan' => $qty['unstarted_qty_tan'],
                'in_progress_qty_tan' => $qty['in_progress_qty_tan'],
                'received_qty_tan' => $qty['received_qty_tan'],
                'production_progress' => $qty['production_progress'],
                'receiving_progress' => $qty['receiving_progress'],
            ];
        }

        return $rows;
    }

    /**
     * 生機発注の編集を保存する。
     *
     * 処理の流れ:
     * 1. 発注の行を止める
     * 2. 禁止項目（数量・品番・工程・開始済み数量、開始後の状態変更）があれば全体を書かない
     * 3. 開始後なら付随6項目だけ更新し、糸引当は触らない
     * 4. 下書きの正式化なら状態だけ正式にし、引当は残す。開始はしない
     * 5. それ以外の開始前なら今の編集のまま（引当の作り直しを含む）。工程は書かない
     *
     * @param  UpdatePurchaseOrderRequest  $request  編集画面から送られた値
     * @param  int  $purchase  発注の内部 ID
     * @param  object  $target  表示用の発注行。開始前の必要糸量の品番に使う
     * @return RedirectResponse  成功なら詳細。拒否・失敗なら編集へ戻る
     */
    private function saveGreigeEdit(
        UpdatePurchaseOrderRequest $request,
        int $purchase,
        object $target,
    ): RedirectResponse {
        try {
            return DB::transaction(function () use ($request, $purchase, $target) {
                $model = PurchaseOrder::query()->lockForUpdate()->findOrFail($purchase);
                $started = $this->greigeHasStart($purchase);
                $newStatus = (string) $request->input('status');

                if ($this->greigeForbiddenKeysPresent($request)
                    || ($started && $newStatus !== (string) $model->status)) {
                    return $this->rejectGreigeEditUnchanged();
                }

                if ($started) {
                    $this->writeGreigeAncillary($model, $request);

                    return redirect()->route('purchases.show', $purchase)
                        ->with('success', '発注を更新しました。');
                }

                if ((string) $model->status === PurchaseOrderStatus::DRAFT
                    && $request->input('save_action') === 'confirm') {
                    return $this->confirmGreigeDraft($request, $purchase, $model);
                }

                return $this->saveUnstartedGreigeEdit($request, $purchase, $target, $model, $newStatus);
            });
        } catch (HttpException|ModelNotFoundException|ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            return back()->withInput()->with('error', '保存できませんでした。内容は変わっていません。');
        }
    }

    /**
     * 開始前の生機編集を、今どおり保存する。
     *
     * 糸不足なら状態変更を拒否する。引当は作り直す（または取消なら解除する）。
     * 工程は書かない。入荷予定日は代表明細へ書く。
     *
     * @param  UpdatePurchaseOrderRequest  $request  編集画面から送られた値
     * @param  int  $purchase  発注の内部 ID
     * @param  object  $target  表示用の発注行。必要糸量の品番に使う
     * @param  PurchaseOrder  $model  止めた発注行
     * @param  string  $newStatus  送られた status
     * @return RedirectResponse  成功なら詳細。糸不足なら編集へ戻る
     */
    private function saveUnstartedGreigeEdit(
        UpdatePurchaseOrderRequest $request,
        int $purchase,
        object $target,
        PurchaseOrder $model,
        string $newStatus,
    ): RedirectResponse {
        if (! in_array($newStatus, PurchaseOrderStatus::keysFor(PurchaseOrderType::GREIGE), true)) {
            return back()->withInput()->withErrors(['status' => '無効な状態です。']);
        }

        $requirements = DemoData::greigeYarnRequirements(
            $target->greige_sku ?? $target->sku,
            (float) ($target->qty_meters ?? $target->qty)
        );
        if (in_array($newStatus, [PurchaseOrderStatus::DRAFT, PurchaseOrderStatus::ORDERED], true)
            && ! YarnInventory::canFulfill($requirements, $purchase)) {
            return back()->withInput()->withErrors([
                'status' => '糸が不足しているためこの状態にできません。',
            ]);
        }
        if ($newStatus === PurchaseOrderStatus::CANCELLED) {
            YarnInventory::releaseGreigePo($purchase);
        } else {
            YarnInventory::setAllocationsForGreigePo(
                $purchase,
                YarnInventory::buildAllocationLines($purchase, $requirements, $newStatus)
            );
        }

        $model->update([
            'supplier_id' => (int) $request->input('supplier_id'),
            'ship_to_id' => (int) $request->input('ship_to_id'),
            'order_date' => $request->input('order_date'),
            'due_date' => $request->input('due_date'),
            'status' => $newStatus,
            'arrival_memo' => (string) $request->input('arrival_memo', ''),
        ]);
        if ($request->filled('finish_date')) {
            $model->primaryLine()?->update(['finish_date' => $request->input('finish_date')]);
        }

        return redirect()->route('purchases.show', $purchase)
            ->with('success', '発注を更新しました。');
    }

    /**
     * 下書きの生機を正式な発注にする。
     *
     * 状態を ordered にする。同じフォームの付随6項目は書いてよい。
     * 糸引当は下書き時点の行を残す。開始登録はしない。
     *
     * @param  UpdatePurchaseOrderRequest  $request  編集画面から送られた値
     * @param  int  $purchase  発注の内部 ID
     * @param  PurchaseOrder  $model  止めた発注行
     * @return RedirectResponse  成功なら詳細へ
     */
    private function confirmGreigeDraft(
        UpdatePurchaseOrderRequest $request,
        int $purchase,
        PurchaseOrder $model,
    ): RedirectResponse {
        $this->writeGreigeAncillary($model, $request);
        $model->update([
            'status' => PurchaseOrderStatus::ORDERED,
        ]);

        return redirect()->route('purchases.show', $purchase)
            ->with('success', '発注を正式にしました。');
    }

    /**
     * 開始後の生機で通す付随6項目を書く。
     *
     * 発注の依頼先・出荷先・発注日・納期・メモと、代表明細の入荷予定日。
     * 状態は書かない。糸引当は触らない。
     *
     * @param  PurchaseOrder  $model  止めた発注行
     * @param  UpdatePurchaseOrderRequest  $request  付随の入力
     * @return void  発注と明細を更新するだけ
     */
    private function writeGreigeAncillary(PurchaseOrder $model, UpdatePurchaseOrderRequest $request): void
    {
        $model->update([
            'supplier_id' => (int) $request->input('supplier_id'),
            'ship_to_id' => (int) $request->input('ship_to_id'),
            'order_date' => $request->input('order_date'),
            'due_date' => $request->input('due_date'),
            'arrival_memo' => (string) $request->input('arrival_memo', ''),
        ]);
        if ($request->filled('finish_date')) {
            $model->primaryLine()?->update(['finish_date' => $request->input('finish_date')]);
        }
    }

    /**
     * 生機の編集で、保存全体を止める項目が付いているか。
     *
     * 数量・品番・工程・開始済み数量の名前が1つでもあれば真。
     * 値の正しさは見ない。空の line_stages は工程が来たとみなさない。
     *
     * @param  Request  $request  編集の送信
     * @return bool  禁止の名前があれば true
     */
    private function greigeForbiddenKeysPresent(Request $request): bool
    {
        foreach ([
            'qty_tan',
            'greige_id',
            'sku',
            'greige_sku',
            'qty',
            'name',
            'stage',
            'started_qty_tan',
        ] as $key) {
            if ($request->exists($key)) {
                return true;
            }
        }

        $lineStages = $request->input('line_stages');

        return is_array($lineStages) && $lineStages !== [];
    }

    /**
     * 生機の編集を拒否し、データを変えずに編集画面へ戻す。
     *
     * 開始の A／B／D には分けない。文言はテストで固定しない。
     *
     * @return RedirectResponse  編集画面へ戻る
     */
    private function rejectGreigeEditUnchanged(): RedirectResponse
    {
        return back()->withInput()->withErrors([
            'update' => 'この内容では保存できません。',
        ]);
    }

    /**
     * 開始後の生機の取消を拒否し、データを変えずに元の画面へ戻す。
     *
     * 引当は解除しない。開始実績は消さない。開始の A／B／D には分けない。
     *
     * @return RedirectResponse  元の画面へ戻る
     */
    private function rejectGreigeCancelUnchanged(): RedirectResponse
    {
        return back()->withErrors([
            'destroy' => 'この発注はキャンセルできません。',
        ]);
    }

    /**
     * 生機発注に生産開始実績があるか。
     *
     * 登録1回の表 greige_production_starts を、発注IDで1件あるか見る。
     * 編集の取消ボタン、開始後の保存分岐、取消の拒否に使う。決まり役の数量は見ない。
     *
     * @param  int  $purchaseOrderId  発注の内部 ID（purchase_orders.id）
     * @return bool  開始登録が1件でもあれば true
     */
    private function greigeHasStart(int $purchaseOrderId): bool
    {
        return GreigeProductionStart::query()
            ->where('purchase_order_id', $purchaseOrderId)
            ->exists();
    }

    /**
     * 生機の編集画面に出す状態の表示名を返す。
     *
     * 下書きはそのまま「下書き」。それ以外は「発注済」にする。
     * 一部入荷・入荷完了は編集では出さない（詳細・一覧の入荷進捗で見る）。
     *
     * @param  string  $status  発注の status 列（draft / ordered など）
     * @return string  「下書き」または「発注済」
     */
    private function greigeEditStatusDisplay(string $status): string
    {
        if ($status === PurchaseOrderStatus::DRAFT) {
            return PurchaseOrderStatus::label(
                PurchaseOrderType::GREIGE,
                PurchaseOrderStatus::DRAFT
            );
        }

        return PurchaseOrderStatus::label(
            PurchaseOrderType::GREIGE,
            PurchaseOrderStatus::ORDERED
        );
    }

    /**
     * リクエストの line_stages を編集可能な明細行へ反映する。
     *
     * @param  PurchaseOrder  $model  更新対象の発注
     * @param  Request  $request  line_stages 配列
     * @param  string  $type  発注種別（生機／製品で処理が分岐）
     * @return void
     *
     * @throws ValidationException  製品明細の工程変更が拒否されたとき
     */
    private function syncLineStages(PurchaseOrder $model, Request $request, string $type): void
    {
        $lineStages = $request->input('line_stages', []);
        if (! is_array($lineStages) || $lineStages === []) {
            return;
        }

        $model->loadMissing('lines');
        foreach ($lineStages as $lineId => $stageValue) {
            $line = $model->lines->firstWhere('id', (int) $lineId);
            if ($line === null || ! PurchaseOrderLineDisplay::manualStageEditable($model, $line)) {
                continue;
            }

            if ($type === PurchaseOrderType::GREIGE) {
                $stage = (string) $stageValue;
                $line->update([
                    'stage' => $stage === ''
                        ? null
                        : PurchaseOrderStages::normalizeGreigeManualStage($stage),
                ]);
            }

            if ($type === PurchaseOrderType::PRODUCT && array_key_exists((string) $lineId, $lineStages)) {
                $stageValue = $lineStages[$lineId];
                $error = GreigeDyeInput::applyLineStageChange(
                    $line,
                    $stageValue !== null && $stageValue !== ''
                        ? (string) $stageValue
                        : null
                );
                if ($error !== null) {
                    throw ValidationException::withMessages([
                        "line_stages.{$lineId}" => $error,
                    ]);
                }
            }
        }
    }
}
