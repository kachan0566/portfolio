<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 入荷の POST で、許可した項目以外が混ざっていないかを見る。
 *
 * 数量の正しさや追加入荷可能は、ここでは見ない。余分が1つでもあれば全体を拒否し、
 * 許可項目だけ通して続けない。A／B／D には分けない。
 * この送信先は糸・製品・生機で共通なので、種別で許可検査を分けない。
 */
class StoreReceivingRequest extends FormRequest
{
    /** @var list<string> 送信の一番外側で許可する名前。type は確認用 */
    private const ALLOWED_TOP_KEYS = [
        '_token',
        'type',
        'po_id',
        'date',
        'entries',
        'qty',
        'qty_tan',
        'qty_meters',
        'rolls',
    ];

    /** @var list<string> 複数明細1行の中で許可する名前。確認用の入荷可能は含めない */
    private const ALLOWED_ENTRY_KEYS = [
        'selected',
        'po_line_id',
        'qty_kg',
        'qty_tan',
        'qty_meters',
        'rolls',
    ];

    /** @var list<string> 反1行の中で許可する名前 */
    private const ALLOWED_ROLL_KEYS = ['tan_qty', 'actual_qty_m'];

    /**
     * この送信を処理してよいか。ログインなどは今回の対象外なので常に true にする。
     *
     * @return bool  常に true。許可外の項目は authorize ではなくキー検査で止める
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * フィールドごとの入力ルール。
     *
     * 数量の形式・上限は本体 register が見る。ここは許可リストの検査だけなので、ルールは置かない。
     *
     * @return array<string, list<string>>  空。許可外は rules の前に拒否する
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * Laravel の検証を始める前に、許可していない名前が無いかを見る。
     *
     * 処理の流れ:
     * 1. 送信全体、明細の各行、反の各行のキーを許可リストと比べる
     * 2. 1つでも余分があれば HTTP 403 で止め、validated() には進まない
     * 3. 余分が無ければ、親の検証（rules は空）へ進む
     *
     * @return void  拒否するときは例外を投げる。通ったときは戻り値を使わない
     *
     * @throws HttpException  許可していない項目があるとき（403）。A／B／D にはしない
     */
    public function validateResolved(): void
    {
        $this->abortIfDisallowedKeysExist();

        parent::validateResolved();
    }

    /**
     * 許可していない名前があれば、処理を続けずに止める。
     *
     * @return void  余分が無いときは何もしない
     *
     * @throws HttpException  許可していない項目があるとき（403）
     */
    private function abortIfDisallowedKeysExist(): void
    {
        if ($this->hasDisallowedKeys()) {
            abort(403);
        }
    }

    /**
     * 送信の一番外側、明細の行、反の行に、許可していない名前があるか。
     *
     * entries や rolls が配列でないときは、その中のキー検査はしない（値の形の扱いは後続）。
     *
     * @return bool  余分な名前が1つでもあれば true
     */
    private function hasDisallowedKeys(): bool
    {
        if ($this->extraKeys($this->all(), self::ALLOWED_TOP_KEYS) !== []) {
            return true;
        }

        $entries = $this->input('entries');
        if (is_array($entries) && $this->entriesHaveDisallowedKeys($entries)) {
            return true;
        }

        $rolls = $this->input('rolls');
        if (is_array($rolls) && $this->rollsHaveDisallowedKeys($rolls)) {
            return true;
        }

        return false;
    }

    /**
     * 複数明細の各行と、その中の反に、許可していない名前があるか。
     *
     * @param  array<int|string, mixed>  $entries  entries の生配列
     * @return bool  余分な名前が1つでもあれば true
     */
    private function entriesHaveDisallowedKeys(array $entries): bool
    {
        foreach ($entries as $row) {
            if (! is_array($row)) {
                continue;
            }
            if ($this->extraKeys($row, self::ALLOWED_ENTRY_KEYS) !== []) {
                return true;
            }

            $rolls = $row['rolls'] ?? null;
            if (is_array($rolls) && $this->rollsHaveDisallowedKeys($rolls)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 反の各行に、許可していない名前があるか。
     *
     * @param  array<int|string, mixed>  $rolls  反の生配列
     * @return bool  余分な名前が1つでもあれば true
     */
    private function rollsHaveDisallowedKeys(array $rolls): bool
    {
        foreach ($rolls as $row) {
            if (! is_array($row)) {
                continue;
            }
            if ($this->extraKeys($row, self::ALLOWED_ROLL_KEYS) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * 実際に来た名前のうち、許可リストに無いものを返す。
     *
     * @param  array<string|int, mixed>  $input  調べる連想配列（外側、明細1行、または反1行）
     * @param  list<string>  $allowed  許可する名前
     * @return list<string|int>  許可に無い名前。無ければ空
     */
    private function extraKeys(array $input, array $allowed): array
    {
        return array_values(array_diff(array_keys($input), $allowed));
    }
}
