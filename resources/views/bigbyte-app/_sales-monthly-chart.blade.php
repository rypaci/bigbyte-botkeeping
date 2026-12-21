@php
    $chartMaximum = 0;
    foreach ($chartSeries as $series) {
        foreach ($series['values'] as $value) {
            $chartMaximum = max($chartMaximum, (float) $value);
        }
    }
@endphp
<div class="box box-default sales-chart-box">
    <div class="box-header with-border">
        <h3 class="box-title">{{ $chartTitle }}</h3>
        <div class="sales-chart-legend">
            @foreach($chartSeries as $seriesName => $series)
                <span><i style="background: {{ $series['color'] }};"></i>{{ $seriesName }}</span>
            @endforeach
        </div>
    </div>
    <div class="box-body">
        <div class="sales-monthly-chart" role="img" aria-label="{{ $chartTitle }}">
            @foreach($monthLabels as $monthIndex => $monthLabel)
                <div class="sales-month-column">
                    <div class="sales-month-bars">
                        @foreach($chartSeries as $series)
                            <?php
                                $value = (float) $series['values'][$monthIndex];
                                $height = $chartMaximum > 0 ? max(0, min(100, ($value / $chartMaximum) * 100)) : 0;
                            ?>
                            <span class="sales-month-bar" title="&#8369;{{ number_format($value, 2) }}" style="height: {{ $height }}%; background: {{ $series['color'] }};"></span>
                        @endforeach
                    </div>
                    <small>{{ $monthLabel }}</small>
                </div>
            @endforeach
        </div>
        @if($chartMaximum <= 0)
            <p class="text-muted text-center sales-chart-empty">No completed sales in this period yet.</p>
        @endif
    </div>
</div>
