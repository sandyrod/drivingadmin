{{-- One lesson of "Mis clases". $canMark: buttons enabled; otherwise they are shown disabled with $lockedHint --}}
@php
    $statusLabels = [
        'scheduled' => [__('Programada'), 'bg-amber-100 text-amber-700'],
        'completed' => [__('Completada'), 'bg-green-100 text-green-700'],
        'no_show' => [__('No asistió'), 'bg-red-100 text-red-700'],
        'cancelled' => [__('Cancelada'), 'bg-slate-200 text-slate-600'],
    ];
    $days = [__('Dom'), __('Lun'), __('Mar'), __('Mié'), __('Jue'), __('Vie'), __('Sáb')];
    $student = $l->student;
    $roadTest = $l->isRoadTest();
    $pickup = $student ? ($student->pickup_location ?: trim(implode(', ', array_filter([$student->address, $student->city, $student->state, $student->zip_code])))) : null;
    $preLicensing = $l->isPreLicensing();
    // Pre-Licensing: the class is at the school, nobody is picked up
    $place = $roadTest ? $l->location : ($preLicensing ? config('app.school_address') : $pickup);
    [$statusText, $statusCls] = $statusLabels[$l->status] ?? [$l->status, 'bg-slate-100 text-slate-600'];
@endphp
<article class="bg-white rounded-2xl border {{ $roadTest ? 'border-violet-300 ring-1 ring-violet-200' : 'border-slate-200' }} shadow-sm overflow-hidden">
    <div class="px-4 pt-3 pb-2 flex items-start justify-between gap-3">
        <div>
            <p class="text-xs font-bold text-slate-500">{{ $days[$l->starts_at->dayOfWeek] }} {{ $l->starts_at->format('m/d/Y') }}</p>
            <p class="text-lg font-black text-slate-900 leading-tight">{{ $l->starts_at->format('g:i A') }} – {{ $l->ends_at->format('g:i A') }}</p>
        </div>
        <div class="text-right space-y-1">
            @if($roadTest)<span class="inline-block bg-violet-600 text-white text-[10px] font-black px-2 py-0.5 rounded">ROAD TEST</span>@endif
            @if($preLicensing)<span class="inline-block bg-teal-600 text-white text-[10px] font-black px-2 py-0.5 rounded">PRE-LICENSING</span>@endif
            <span class="block text-[10px] font-bold px-2 py-0.5 rounded-full {{ $statusCls }}">{{ $statusText }}</span>
        </div>
    </div>

    <div class="px-4 pb-3 space-y-1.5 text-sm">
        <p class="font-bold text-slate-800"><i class="fa-solid fa-user text-brand w-4"></i>
            {{ $student ? trim($student->first_name . ' ' . $student->last_name) : __('Estudiante eliminado') }}
            @if($student?->transmission)<span class="text-xs font-normal text-slate-500">· {{ __($student->transmission) }}</span>@endif
        </p>
        @if($student?->phone)
            <p><i class="fa-solid fa-phone text-brand w-4"></i>
                <a href="tel:{{ preg_replace('/[^\d+]/', '', $student->phone) }}" class="text-brand font-semibold">{{ $student->phone }}</a></p>
        @endif
        @if($place)
            <p class="text-slate-600"><i class="fa-solid fa-location-dot text-brand w-4"></i>
                <span class="text-xs font-bold uppercase text-slate-400">{{ $roadTest ? __('Examen') : ($preLicensing ? __('Lugar') : __('Recoger en')) }}:</span> {{ $place }}</p>
            <p class="flex gap-4 text-xs pl-5">
                <a href="{{ \App\Models\Lesson::googleMapsUrl($place) }}" target="_blank" rel="noopener" class="text-brand font-semibold"><i class="fa-solid fa-map-location-dot"></i> Google Maps</a>
                <a href="{{ \App\Models\Lesson::appleMapsUrl($place) }}" target="_blank" rel="noopener" class="text-brand font-semibold"><i class="fa-brands fa-apple"></i> Apple Maps</a>
            </p>
        @endif
        @if($l->vehicle)
            <p class="text-slate-600"><i class="fa-solid fa-car text-brand w-4"></i> {{ $l->vehicle->brand }} [{{ $l->vehicle->plate }}]</p>
        @endif
        @if($l->notes)
            <p class="text-slate-600"><i class="fa-solid fa-note-sticky text-brand w-4"></i> {{ $l->notes }}</p>
        @endif
        @if($student?->restrictions)
            <p class="text-slate-600"><i class="fa-solid fa-glasses text-brand w-4"></i> {{ __('Restricción:') }} {{ $student->restrictions }}</p>
        @endif
        @if($l->status === 'cancelled')
            <div class="mt-2 rounded-xl bg-red-50 border border-red-200 px-3 py-2 text-xs text-red-800">
                <p><span class="font-black uppercase">{{ __('Motivo de cancelación') }}:</span> {{ $l->cancel_reason ?: __('Sin motivo registrado') }}</p>
                @if($l->cancelled_by || $l->cancelled_at)
                    <p class="text-red-600/80 mt-0.5">{{ $l->cancelled_by }}{{ $l->cancelled_by && $l->cancelled_at ? ' · ' : '' }}{{ $l->cancelled_at?->format('m/d/Y g:i A') }}</p>
                @endif
            </div>
        @endif
    </div>

    @if($l->status === 'cancelled')
        <p class="text-[11px] text-slate-400 text-center py-1.5 bg-slate-50 border-t border-slate-100">{{ $lockedHint }}</p>
    @elseif($canMark)
        <div class="grid grid-cols-2 border-t border-slate-100">
            <form method="POST" action="{{ route('instructor.portal.status', [$token, $l->id]) }}"
                data-msg="{{ __('¿Marcar la clase de :name como COMPLETADA?', ['name' => $student?->first_name ?: __('este estudiante')]) }}" onsubmit="return confirm(this.dataset.msg)">
                @csrf
                <input type="hidden" name="status" value="completed">
                <button class="w-full py-3.5 bg-green-600 hover:bg-green-700 text-white font-bold text-sm"><i class="fa-solid fa-check"></i> {{ __('Completada') }}</button>
            </form>
            <form method="POST" action="{{ route('instructor.portal.status', [$token, $l->id]) }}"
                data-msg="{{ __('¿Marcar que :name NO ASISTIÓ?', ['name' => $student?->first_name ?: __('el estudiante')]) }}" onsubmit="return confirm(this.dataset.msg)">
                @csrf
                <input type="hidden" name="status" value="no_show">
                <button class="w-full py-3.5 bg-white hover:bg-red-50 text-red-600 font-bold text-sm border-l border-slate-100"><i class="fa-solid fa-user-xmark"></i> {{ __('No asistió') }}</button>
            </form>
        </div>
    @else
        <div class="grid grid-cols-2 border-t border-slate-100" title="{{ $lockedHint }}">
            {{-- Scheduled (not completed yet): green, still locked until the class starts --}}
            <button type="button" disabled class="w-full py-3.5 font-bold text-sm cursor-not-allowed {{ $l->status === 'completed' ? 'bg-green-50 text-green-700/60' : ($l->status === 'scheduled' ? 'bg-green-600/80 text-white' : 'bg-slate-100 text-slate-400') }}"><i class="fa-solid fa-check"></i> {{ __('Completada') }}</button>
            <button type="button" disabled class="w-full py-3.5 font-bold text-sm cursor-not-allowed border-l border-slate-200 {{ $l->status === 'no_show' ? 'bg-red-50 text-red-600/60' : 'bg-slate-100 text-slate-400' }}"><i class="fa-solid fa-user-xmark"></i> {{ __('No asistió') }}</button>
        </div>
        <p class="text-[11px] text-slate-400 text-center py-1.5 bg-slate-50">{{ $lockedHint }}</p>
    @endif

    @if($roadTest && $l->status === 'scheduled')
        <details class="border-t border-slate-100 group">
            <summary class="list-none cursor-pointer w-full py-3 text-center text-sm font-bold text-slate-600 hover:bg-slate-50">
                <i class="fa-solid fa-ban"></i> {{ __('Cancelar Road Test') }}
            </summary>
            <form method="POST" action="{{ route('instructor.portal.status', [$token, $l->id]) }}" class="px-4 pb-4 space-y-2"
                data-msg="{{ __('¿Cancelar el Road Test de :name?', ['name' => $student?->first_name ?: __('este estudiante')]) }}" onsubmit="return confirm(this.dataset.msg)">
                @csrf
                <input type="hidden" name="status" value="cancelled">
                <label class="block text-xs font-bold text-slate-500">{{ __('Motivo de la cancelación') }} <span class="text-red-600">*</span>
                    <textarea name="reason" required maxlength="500" rows="2" class="mt-1 w-full rounded-xl border border-slate-300 px-3 py-2 text-sm font-normal text-slate-800 focus:border-brand focus:outline-none"
                        placeholder="{{ __('Ej.: el DMV canceló la cita, el estudiante no trajo documentos...') }}"></textarea>
                </label>
                <button class="w-full py-3 rounded-xl bg-red-600 hover:bg-red-700 text-white font-bold text-sm"><i class="fa-solid fa-ban"></i> {{ __('Confirmar cancelación') }}</button>
            </form>
        </details>
    @endif
</article>
