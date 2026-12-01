{{-- Public price list (packages or individual services), shared with customers by link. No login. --}}
@extends('documents.layout')

@php
    $today = now()->startOfDay();
    $money = fn ($v) => '$' . number_format((float) $v, fmod((float) $v, 1) == 0.0 ? 0 : 2);
    $phone = config('app.school_phone');
    $website = config('app.school_website');
    $lang = app()->getLocale();
    // Description items, one per line (comma, " & ", " + " or new line), like the website
    $features = fn ($text) => array_values(array_filter(array_map('trim', preg_split('/\r?\n|,|\s&\s|\s\+\s/', (string) $text))));
    $total = $groups->sum(fn ($g) => count($g['items']));
@endphp

@section('title', $title)
@section('width', 'max-w-3xl')
@section('public', true)
@section('doc_type', __('Lista de Precios'))

@section('doc_meta')
    <p class="text-sm font-semibold mt-1">{{ $title }}</p>
    <p class="text-xs text-white/80 mt-0.5">{{ __('Precios vigentes al :date', ['date' => $today->isoFormat('LL')]) }}</p>
@endsection

@section('content')
    @if ($total === 0)
        <p class="text-center text-slate-500 py-10">
            {{ $kind === 'packages' ? __('No hay paquetes disponibles por ahora.') : __('No hay servicios disponibles por ahora.') }}
        </p>
    @endif

    <div class="space-y-8">
        @foreach ($groups as $group)
            <section>
                @if ($group['name'])
                    <h2 class="text-sm font-black uppercase tracking-wider text-brand border-b-2 border-brand/20 pb-2 mb-3">{{ $group['name'] }}</h2>
                @endif

                <div class="{{ $kind === 'packages' ? 'space-y-3' : 'divide-y divide-slate-100' }}">
                    @foreach ($group['items'] as $p)
                        @php
                            $sale = $p->saleIsActive();
                            $highlight = $p->is_featured || $sale;
                            $badge = $p->badge_text ?: ($p->is_featured ? __('Más popular') : __('Oferta especial'));
                        @endphp

                        @if ($kind === 'packages')
                            <div class="rounded-xl border {{ $highlight ? 'border-brand bg-brand-light/40' : 'border-slate-200' }} p-4 flex justify-between gap-4" style="break-inside: avoid">
                                <div class="min-w-0">
                                    <p class="font-bold text-slate-800 flex flex-wrap items-center gap-2">
                                        {{ $p->name }}
                                        @if ($highlight)
                                            <span class="bg-brand text-white text-[10px] font-bold uppercase tracking-wide px-2 py-0.5 rounded-full">{{ $badge }}</span>
                                        @endif
                                    </p>
                                    <ul class="mt-1.5 space-y-0.5 text-sm text-slate-600">
                                        @if ($p->lessons > 0)
                                            <li><span class="text-emerald-500 font-bold">✓</span>
                                                {{ $p->lessons === 1
                                                    ? __(':n clase de manejo (:min min)', ['n' => 1, 'min' => $lessonMinutes])
                                                    : __(':n clases de manejo (:min min c/u)', ['n' => $p->lessons, 'min' => $lessonMinutes]) }}
                                            </li>
                                        @endif
                                        @foreach ($features($p->description) as $f)
                                            <li><span class="text-emerald-500 font-bold">✓</span> {{ $f }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                                <div class="text-right shrink-0">
                                    @if ($sale)
                                        <p class="text-sm text-slate-400 line-through font-semibold">{{ $money($p->price) }}</p>
                                    @endif
                                    <p class="text-2xl font-black text-brand leading-tight">{{ $money($p->currentPrice()) }}</p>
                                    @if ($sale)
                                        <p class="text-[11px] font-bold text-emerald-600 mt-0.5">{{ __('Ahorra :amount', ['amount' => $money($p->price - $p->sale_price)]) }}</p>
                                        @if ($p->sale_ends_on)
                                            <p class="text-[11px] text-slate-500">{{ __('Oferta hasta :date', ['date' => $p->sale_ends_on->isoFormat('ll')]) }}</p>
                                        @endif
                                    @endif
                                </div>
                            </div>
                        @else
                            <div class="py-3 flex justify-between gap-4" style="break-inside: avoid">
                                <div class="min-w-0">
                                    <p class="font-semibold text-slate-700 flex flex-wrap items-center gap-2">
                                        {{ $p->name }}
                                        @if ($highlight)
                                            <span class="bg-brand text-white text-[10px] font-bold uppercase tracking-wide px-2 py-0.5 rounded-full">{{ $p->badge_text ?: ($p->is_featured ? __('Mejor valor') : __('Oferta especial')) }}</span>
                                        @endif
                                    </p>
                                    @if ($p->description)
                                        <p class="text-xs text-slate-400 italic">{{ $p->description }}</p>
                                    @endif
                                    @if ($sale)
                                        <p class="text-[11px] font-bold text-emerald-600">
                                            {{ __('Ahorra :amount', ['amount' => $money($p->price - $p->sale_price)]) }}@if ($p->sale_ends_on) · {{ __('Oferta hasta :date', ['date' => $p->sale_ends_on->isoFormat('ll')]) }}@endif
                                        </p>
                                    @endif
                                </div>
                                <div class="text-right shrink-0 whitespace-nowrap">
                                    @if ($sale)
                                        <span class="text-xs text-slate-400 line-through mr-1">{{ $money($p->price) }}</span>
                                    @endif
                                    <span class="text-lg font-black text-brand">{{ $money($p->currentPrice()) }}</span>
                                </div>
                            </div>
                        @endif
                    @endforeach
                </div>
            </section>
        @endforeach
    </div>

    @if ($phone || $website)
        <div class="mt-8 rounded-xl bg-brand-light/60 border border-brand/20 p-4 text-center" style="break-inside: avoid">
            <p class="text-sm font-bold text-slate-700">{{ __('Llámanos o escríbenos para inscribirte:') }}</p>
            <p class="text-sm text-brand font-semibold mt-1 space-x-3">
                @if ($phone)
                    <a href="tel:{{ preg_replace('/[^0-9+]/', '', $phone) }}" class="hover:underline">{{ $phone }}</a>
                @endif
                @if ($website)
                    <a href="{{ $website }}" class="hover:underline">{{ preg_replace('#^https?://|/$#', '', $website) }}</a>
                @endif
            </p>
        </div>
    @endif
@endsection

@section('footer_note', __('Precios sujetos a cambio sin previo aviso.'))

@section('extra_buttons')
    <a href="{{ request()->url() }}?lang={{ $lang === 'es' ? 'en' : 'es' }}"
        class="bg-white border border-brand/30 text-brand hover:bg-brand-light font-semibold px-6 py-2.5 rounded-xl text-sm transition">
        {{ $lang === 'es' ? 'English' : 'Español' }}
    </a>
@endsection
