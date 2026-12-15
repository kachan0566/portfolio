<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 生産開始の POST で、許可した項目以外が混ざっていないかを見る。
 *
 * 数量の正しさや発注の対象判定は、ここでは見ない。余分が1つでもあれば全体を拒否し、
 * 許可項目だけ通して続けない。A／B／D には分けない。
 */
class StoreGreigeProductionStartRequest extends FormRequest
{
    /** @var list<string> 送信の一番外側で許可する名前。発注IDは URL 側 */
    private const ALLOWED_TOP_KEYS = ['_token', 'request_id', 'lines'];

    /** @var list<string> 明細1行の中で許可する名前。確認用の数量は含めない */
    private const ALLOWED_LINE_KEYS = ['selected', 'purchase_order_line_id', 'qty_tan'];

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
     * 1. 送信全体と、明細の各行のキーを許可リストと比べる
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
     * 送信の一番外側、または明細の行の中に、許可していない名前があるか。
     *
     * lines が配列でないときは、行の中のキー検査はしない（値の形の扱いは後続）。
     *
     * @return bool  余分な名前が1つでもあれば true
     */
    private function hasDisallowedKeys(): bool
    {
        if ($this->extraKeys($this->all(), self::ALLOWED_TOP_KEYS) !== []) {
            return true;
        }

        $lines = $this->input('lines');
        if (! is_array($lines)) {
            return false;
        }

        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }
            if ($this->extraKeys($line, self::ALLOWED_LINE_KEYS) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * 実際に来た名前のうち、許可リストに無いものを返す。
     *
     * @param  array<string|int, mixed>  $input  調べる連想配列（送信の外側、または明細1行）
     * @param  list<string>  $allowed  許可する名前
     * @return list<string|int>  許可に無い名前。無ければ空
     */
    private function extraKeys(array $input, array $allowed): array
    {
        return array_values(array_diff(array_keys($input), $allowed));
    }
}
