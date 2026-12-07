@php
    $line = \App\Domain\Websites\Picks::stateLine($getRecord());
@endphp
@if ($line !== 'Not on a website')
    <div>
        <h3 style="font-weight:600;font-size:1.05rem">Websites</h3>
        <p style="font-size:.9rem;margin-top:.5rem">{{ $line }}</p>
    </div>
@endif
