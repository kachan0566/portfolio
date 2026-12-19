@php
    $formId = 'purchase-arrival-'.($purchase->purchase_order_line_id ?? $purchase->id);
    $expectedDate = \App\Support\Core\DemoData::expectedArrivalDate($purchase);
@endphp
<td>
    <form id="{{ $formId }}" method="POST" action="{{ route('purchases.patch-arrival', $purchase->id) }}"
          style="display:flex;flex-direction:column;gap:4px;min-width:120px;">
        @csrf
        @method('PATCH')
        @foreach ($search ?? [] as $key => $value)
            @if ($value !== '')
                <input type="hidden" name="{{ $key }}" value="{{ $value }}">
            @endif
        @endforeach
        <label class="label" style="font-size:11px;margin-bottom:2px;">入荷予定日</label>
        <input class="input" type="date" name="expected_arrival_date"
               value="{{ old('expected_arrival_date', $expectedDate) }}" style="font-size:12px;padding:4px 8px;">
    </form>
</td>
<td>
    <div style="display:flex;flex-direction:column;gap:4px;min-width:140px;">
        <label class="label" style="font-size:11px;margin-bottom:2px;">メモ</label>
        <textarea form="{{ $formId }}" class="textarea" name="arrival_memo" rows="2"
                  placeholder="例）染工場から連絡あり" style="font-size:12px;min-height:40px;">{{ old('arrival_memo', $purchase->arrival_memo ?? '') }}</textarea>
        <button form="{{ $formId }}" type="submit" class="btn btn-secondary btn-sm" style="align-self:flex-start;">保存</button>
    </div>
</td>
