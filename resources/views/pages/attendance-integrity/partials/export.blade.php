{{-- Export buttons for one report under the current filters. Params: report, extra (array, optional), formats (optional, default Excel/CSV/PDF), size ('sm' default, '' for header-sized). --}}
@if($can['export'])
    <div class="aim-btn-group" role="group" aria-label="Export">
        @foreach($formats ?? ['xlsx' => 'Excel', 'csv' => 'CSV', 'pdf' => 'PDF'] as $format => $label)
            <a href="{{ route('attendance.integrity.reports.export', ['report' => $report] + ($extra ?? []) + $query + ['format' => $format]) }}" class="aim-btn {{ ($size ?? 'sm') ? 'aim-btn--'.($size ?? 'sm') : '' }}">@if($loop->first)<i data-lucide="download"></i>@endif {{ $label }}</a>
        @endforeach
    </div>
@endif
