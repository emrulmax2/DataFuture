@php
    $glBelow = array_sum(array_column($cards, 'below60'));

    // Over every register taken across the groups, not the mean of the group
    // percentages: a group with few registers must not weigh as much as a big one.
    $glMarks = array_sum(array_column($cards, 'marks'));
    $glAvg = $glMarks > 0 ? (int) round(array_sum(array_column($cards, 'attended')) * 100 / $glMarks) : null;
    $glAvgTone = \App\Support\GroupLeaderPresenter::tone($glAvg);
@endphp

<div class="gl-headstats">
    <div>
        <span class="gl-headstat__value">{{ count($cards) }}</span>
        <span class="gl-headstat__label">Groups assigned</span>
    </div>
    <div>
        <span class="gl-headstat__value">{{ array_sum(array_column($cards, 'students')) }}</span>
        <span class="gl-headstat__label">Students</span>
    </div>
    <div>
        <span class="gl-headstat__value">{{ array_sum(array_column($cards, 'modules')) }}</span>
        <span class="gl-headstat__label">Modules</span>
    </div>
    <div>
        <span class="gl-headstat__value {{ $glAvgTone === 'red' ? 'is-danger' : '' }}">{{ $glAvg === null ? '—' : $glAvg.'%' }}</span>
        <span class="gl-headstat__label">Average attendance</span>
    </div>
    <div>
        <span class="gl-headstat__value {{ $glBelow > 0 ? 'is-danger' : '' }}">{{ $glBelow }}</span>
        <span class="gl-headstat__label">Attendance below 60%</span>
    </div>
</div>
