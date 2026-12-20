{{-- 数量と進捗名は窓口が渡した forLine の値だけ出す。ここで足し算しない --}}
@php
    use App\Support\Qty\QtyHelper;

    $greigeLineProgress = $greigeLineProgress ?? [];
@endphp
@if ($greigeLineProgress === [])
    <p class="t-muted" style="margin:0;font-size:13px;">生産状況はまだありません。</p>
@else
    <div class="table-wrap">
        <table class="data data--compact" id="greige-production-status-table">
            <thead>
                <tr>
                    <th>品番</th>
                    <th class="num">発注数量</th>
                    <th class="num">未生産</th>
                    <th class="num">生産中</th>
                    <th class="num">入荷済み</th>
                    <th>生産進捗</th>
                    <th>入荷進捗</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($greigeLineProgress as $line)
                    <tr data-sku="{{ $line['sku'] }}">
                        <td class="code-cell t-strong">{{ $line['sku'] }}</td>
                        <td class="num mono">{{ QtyHelper::formatTanCount($line['qty_tan']) }}反</td>
                        <td class="num mono">{{ QtyHelper::formatTanCount($line['unstarted_qty_tan']) }}反</td>
                        <td class="num mono">{{ QtyHelper::formatTanCount($line['in_progress_qty_tan']) }}反</td>
                        <td class="num mono">{{ QtyHelper::formatTanCount($line['received_qty_tan']) }}反</td>
                        <td>
                            @if ($line['production_progress'] !== '')
                                <span class="badge badge-indigo badge--plain">{{ $line['production_progress'] }}</span>
                            @endif
                        </td>
                        <td>
                            @if ($line['receiving_progress'] !== '')
                                <span class="badge badge-indigo badge--plain">{{ $line['receiving_progress'] }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
