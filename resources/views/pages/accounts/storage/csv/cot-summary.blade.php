{{-- What became of a Capital On Tap upload's receipts; shown once, straight after the upload. --}}
@php
    $lists = [
        ['items' => $cot['missing'], 'title' => 'without a receipt. Attach these by hand (red button)', 'one' => 'transaction', 'many' => 'transactions'],
        ['items' => $cot['shared'], 'title' => 'given the same receipt as another identical one. Please check', 'one' => 'transaction', 'many' => 'transactions'],
        ['items' => $cot['unused'], 'title' => 'that matched no transaction', 'one' => 'receipt', 'many' => 'receipts'],
        ['items' => $cot['ignored'], 'title' => 'skipped: not a Capital On Tap receipt name or type', 'one' => 'file', 'many' => 'files'],
    ];
    $clean = $cot['attached'] === $cot['expected'];
@endphp
<div class="alert {{ $clean ? 'alert-success-soft' : 'alert-warning-soft' }} show mb-5" role="status" data-cot-summary>
    <div class="flex items-center font-medium">
        <i data-lucide="{{ $clean ? 'check-circle' : 'alert-circle' }}" class="w-5 h-5 mr-2"></i>
        {{ $cot['attached'] }} of {{ $cot['expected'] }} receipts attached
    </div>
    @if($cot['recorded'])
        <div class="mt-2">
            {{ count($cot['recorded']) }} card {{ count($cot['recorded']) === 1 ? 'payment' : 'payments' }} left out, already in the accounts as {{ count($cot['recorded']) === 1 ? 'a transfer' : 'transfers' }}: {{ implode(', ', $cot['recorded']) }}
        </div>
    @endif
    @foreach($lists as $list)
        @if($list['items'])
            <details class="mt-2">
                <summary class="cursor-pointer">{{ count($list['items']) }} {{ count($list['items']) === 1 ? $list['one'] : $list['many'] }} {{ $list['title'] }}</summary>
                <ul class="list-disc pl-5 mt-1 max-h-60 overflow-y-auto">
                    @foreach($list['items'] as $item)
                        <li>{{ $item }}</li>
                    @endforeach
                </ul>
            </details>
        @endif
    @endforeach
</div>
