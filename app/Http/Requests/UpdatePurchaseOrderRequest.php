<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 発注編集の PUT で、許可した項目以外が混ざっていないかを見る。
 *
 * 余分が1つでもあれば全体を拒否し、許可項目だけ通して続けない。
 * CSRF と PUT の確認用、製品の工程、下書きの正式化ボタンは許可する。
 * A／B／D には分けない。
 */
class UpdatePurchaseOrderRequest extends FormRequest
{
    /** @var list<string> 送信の一番外側で許可する名前 */
    private const ALLOWED_KEYS = [
        '_token',
        '_method',
        'supplier_id',
        'ship_to_id',
        'order_date',
        'due_date',
        'status',
        'finish_date',
        'arrival_memo',
        'save_action',
        'stage',
        'line_stages',
    ];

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
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['required', 'integer'],
            'ship_to_id' => ['required', 'integer'],
            'order_date' => ['required', 'date'],
            'due_date' => ['required', 'date', 'after_or_equal:order_date'],
            'status' => ['required', 'string'],
            'finish_date' => ['nullable', 'date'],
            'arrival_memo' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'supplier_id' => '依頼先',
            'ship_to_id' => '出荷先',
            'order_date' => '発注日',
            'due_date' => '納期',
            'status' => '状態',
            'finish_date' => '入荷予定日',
            'arrival_memo' => 'メモ',
        ];
    }

    /**
     * Laravel の検証を始める前に、許可していない名前が無いかを見る。
     *
     * @return void  拒否するときは例外を投げる。通ったときは戻り値を使わない
     *
     * @throws HttpException  許可していない項目があるとき（403）。A／B／D にはしない
     */
    public function validateResolved(): void
    {
        if ($this->extraKeys() !== []) {
            abort(403);
        }

        parent::validateResolved();
    }

    /**
     * 実際に来た名前のうち、許可リストに無いものを返す。
     *
     * @return list<string|int>  許可に無い名前。無ければ空
     */
    private function extraKeys(): array
    {
        return array_values(array_diff(array_keys($this->all()), self::ALLOWED_KEYS));
    }
}
