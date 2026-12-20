<?php

namespace App\Http\Requests;

use App\Support\Master\ListSearch;
use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * 一覧の入荷予定日・メモの PATCH で、許可した項目以外が混ざっていないかを見る。
 *
 * 検索の hidden と CSRF は確認用なので許可する。余分が1つでもあれば全体を拒否し、
 * 許可項目だけ通して続けない。A／B／D には分けない。
 */
class PatchPurchaseArrivalRequest extends FormRequest
{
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
     * @return array<string, array<int, string>>  入荷予定日とメモだけ確認する
     */
    public function rules(): array
    {
        return [
            'expected_arrival_date' => ['nullable', 'date'],
            'arrival_memo' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'expected_arrival_date' => '入荷予定日',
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
        $allowed = array_merge(
            ['_token', '_method', 'expected_arrival_date', 'arrival_memo'],
            ListSearch::PARAMS,
        );

        return array_values(array_diff(array_keys($this->all()), $allowed));
    }
}
