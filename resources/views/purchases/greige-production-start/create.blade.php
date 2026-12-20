@extends('layouts.app')

@section('title', '生産開始登録')
@section('breadcrumb', '取引 / 発注管理 / 詳細 / 生産開始登録')

@section('content')
    @php
        $tanStep = \App\Support\Qty\QtyHelper::TAN_STEP;
        $formatTan = static fn (float $qtyTan): string => number_format(
            $qtyTan,
            \App\Support\Qty\QtyHelper::TAN_DECIMALS,
            '.',
            ''
        );
        $yarnShortages = $yarnShortages ?? [];
        $yarnShortageBySku = $yarnShortageBySku ?? [];
    @endphp

    <div class="page-header">
        <div>
            <h1>生産開始登録</h1>
        </div>
    </div>

    <div class="card" style="margin-bottom:16px;">
        <div class="card__head"><h2 class="card__title">発注情報</h2></div>
        <div class="card__body">
            <div class="stat-row">
                <div class="stat-row__item">
                    <div class="stat-row__label">発注番号</div>
                    <div class="stat-row__value code-cell">{{ $purchase->code }}</div>
                </div>
                <div class="stat-row__item">
                    <div class="stat-row__label">発注先</div>
                    <div class="stat-row__value">{{ $purchase->supplier?->name }}</div>
                </div>
                <div class="stat-row__item">
                    <div class="stat-row__label">発注日</div>
                    <div class="stat-row__value">{{ $purchase->order_date?->toDateString() }}</div>
                </div>
                <div class="stat-row__item">
                    <div class="stat-row__label">納期</div>
                    <div class="stat-row__value">{{ $purchase->due_date?->toDateString() }}</div>
                </div>
            </div>
        </div>
    </div>

    {{-- 数量は窓口が渡した forLine の値だけ出す。ここで足し算しない --}}
    <form method="post">
        @csrf
        <input type="hidden" name="request_id" value="{{ $requestId }}">

        <div class="card" style="margin-bottom:16px;">
            <div class="card__head"><h2 class="card__title">発注明細</h2></div>
            <div class="card__body">
                @if ($errorMessage !== '')
                    <div class="alert alert-danger" style="margin-bottom:16px; align-items: flex-start;">
                        @include('partials.ui.icon', ['name' => 'alert'])
                        <div style="flex: 1; min-width: 0;">
                            {{ $errorMessage }}
                            {{-- 糸の内訳は渡された不足だけ出す。ここで必要量を計算しない --}}
                            @if ($yarnShortages !== [])
                                <p style="margin-top:12px;">不足している糸の詳細</p>
                                <div class="table-wrap">
                                    <table class="data">
                                        <thead>
                                            <tr>
                                                <th>糸品番</th>
                                                <th class="num">合計必要量</th>
                                                <th class="num">実在庫</th>
                                                <th class="num">不足量</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($yarnShortages as $shortage)
                                                <tr>
                                                    <td class="code-cell">{{ $shortage['material_sku'] }}</td>
                                                    <td class="num mono">{{ $shortage['required_kg'] }}kg</td>
                                                    <td class="num mono">{{ $shortage['stock_kg'] }}kg</td>
                                                    <td class="num mono">{{ $shortage['shortage_kg'] }}kg</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                <p style="margin-top:12px;">生機品番ごとの必要糸量</p>
                                <div class="table-wrap">
                                    <table class="data">
                                        <thead>
                                            <tr>
                                                <th>品番</th>
                                                @foreach ($yarnShortages as $shortage)
                                                    <th class="num">{{ $shortage['material_sku'] }}</th>
                                                @endforeach
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($yarnShortageBySku as $greigeSku => $byMaterialSku)
                                                <tr>
                                                    <td class="code-cell">{{ $greigeSku }}</td>
                                                    @foreach ($yarnShortages as $shortage)
                                                        <td class="num mono">
                                                            @if (array_key_exists($shortage['material_sku'], $byMaterialSku))
                                                                {{ $byMaterialSku[$shortage['material_sku']] }} kg
                                                            @endif
                                                        </td>
                                                    @endforeach
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                <p class="field-hint" style="margin-top:12px;">
                                    必要糸量はロス込み。発注残の糸は実在庫に含めません。
                                </p>
                            @endif
                        </div>
                    </div>
                @endif

                <p>生産開始する明細を選択してください。数量は0.25反以上、0.25反刻みで入力してください。</p>

                <div class="table-wrap">
                    <table class="data">
                        <thead>
                            <tr>
                                <th>対象</th>
                                <th>品番</th>
                                <th class="num">発注</th>
                                <th class="num">累計開始</th>
                                <th class="num">開始可能</th>
                                <th class="num">入荷済</th>
                                <th class="num">今回開始</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($lines as $index => $line)
                                <tr>
                                    <td>
                                        <input type="hidden" name="lines[{{ $index }}][purchase_order_line_id]" value="{{ $line['id'] }}">
                                        @if ($line['selectable'])
                                            <input type="checkbox" name="lines[{{ $index }}][selected]" value="1"
                                                @checked((string) ($postedLines[$index]['selected'] ?? '') === '1')>
                                        @else
                                            <input type="checkbox" disabled>
                                        @endif
                                    </td>
                                    <td class="code-cell t-strong">{{ $line['sku'] }}</td>
                                    <td class="num mono">{{ $formatTan($line['qty_tan']) }}</td>
                                    <td class="num mono">{{ $formatTan($line['started_qty_tan']) }}</td>
                                    <td class="num mono">{{ $formatTan($line['unstarted_qty_tan']) }}</td>
                                    <td class="num mono">{{ $formatTan($line['received_qty_tan']) }}</td>
                                    <td class="num mono">
                                        @if ($line['selectable'])
                                            <input class="input mono" type="number" name="lines[{{ $index }}][qty_tan]"
                                                   min="{{ $tanStep }}" step="{{ $tanStep }}"
                                                   value="{{ $postedLines[$index]['qty_tan'] ?? '' }}">
                                        @else
                                            —
                                        @endif
                                        @if (! empty($lineErrors[$line['id']]))
                                            <p class="field-error">{{ $lineErrors[$line['id']] }}</p>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <p class="field-hint" style="margin-top:12px;">
                    単位：反。開始可能数量は発注数量 − 累計生産開始数量。糸在庫は登録時に確認します。
                </p>
            </div>
        </div>

        <div class="card" style="margin-bottom:16px;">
            <div class="card__body">
                <p>登録すると糸の現在庫と引当数量が減少します。</p>
                <p>登録後の生産開始実績は修正・取消できません。</p>
            </div>
        </div>

        <div class="actions">
            <a href="{{ route('purchases.show', $purchase->id) }}" class="btn btn-secondary">キャンセル</a>
            <button type="submit" class="btn btn-primary">生産開始登録</button>
        </div>
    </form>
@endsection
