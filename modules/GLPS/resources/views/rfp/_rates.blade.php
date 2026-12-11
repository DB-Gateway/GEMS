<div class="rfp-section">
    <div class="rfp-section-body"><h2 class="rfp-section-title" style="margin-bottom:6px">Regional fallback fees · 2026</h2><p class="rfp-hint">Workbook model presets supply the full LTO, PNP, MISC, convenience and service breakdown. These regional PNP/MISC charges apply to models without a full model preset. Average sales covers January–June.</p></div>
    <div class="table-responsive"><table class="glps-table rfp-reference">
        <thead><tr><th>Area</th><th>Average sales</th><th>LTO</th><th>PNP</th><th>MISC</th><th>PNP + MISC</th><th class="wide">Check payee</th><th>Liaison officer</th><th class="wide">Payment channel</th><th class="wide">Remarks</th></tr></thead>
        <tbody>@foreach($areaRates as $area => $rate)<tr>
            <td>{{ $area }}</td><td>{{ number_format($rate['average_sales']) }}</td>
            <td>Per vehicle preset</td>
            @foreach(['pnp_fee','misc_fee'] as $fee)<td>₱{{ number_format($rate[$fee], 2) }}</td>@endforeach
            <td class="rate-total">₱{{ number_format($rate['total'], 2) }}</td><td>{{ $rate['payee'] }}</td><td>{{ $rate['liaison'] ?: 'N/A' }}</td><td>{{ $rate['payment_channel'] }}</td><td>{{ $rate['remarks'] ?: '—' }}</td>
        </tr>@endforeach</tbody>
    </table></div>
    <div class="rfp-section-body"><p class="rfp-hint" style="margin:0">Payee and payment channel defaults follow the selected area. Authorized fee editors can update model breakdowns and regional fallback amounts on the fees page.</p></div>
</div>
