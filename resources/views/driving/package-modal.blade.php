{{-- Ledger "+" → bill one or more packages/services in one invoice (the first one becomes the enrollment package if the student has none). Opened by openPackageModal() (scripts-package-modal). --}}
<div id="package-modal" class="hidden fixed inset-0 z-[70] flex items-start sm:items-center justify-center bg-black/60 p-2 sm:p-4"
    onclick="if (event.target === this) closePackageModal()" role="dialog" aria-modal="true" aria-labelledby="pkm-title">
    <form id="pkm-form" onsubmit="savePackageModal(event)" class="w-full max-w-2xl bg-slate-900 border border-slate-800 rounded-2xl shadow-2xl overflow-hidden">
        <div class="flex items-start justify-between gap-3 px-5 py-4 border-b border-slate-800">
            <div class="min-w-0">
                <h3 id="pkm-title" class="text-base font-bold text-slate-100 flex items-center gap-2">
                    <i class="fa-solid fa-box-open text-amber-500"></i> {{ __('Asignar paquete') }}
                </h3>
                <p id="pkm-student" class="text-xs text-slate-400 mt-0.5 truncate"></p>
            </div>
            <button type="button" onclick="closePackageModal()" class="w-8 h-8 shrink-0 rounded-lg text-slate-400 hover:bg-slate-800 hover:text-slate-100" title="{{ __('Cerrar') }}">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <div class="p-5 space-y-4">
            <div>
                <div class="flex items-center justify-between mb-1">
                    <span class="block text-[10px] font-bold uppercase tracking-wider text-slate-500">{{ __('Paquetes y servicios') }}</span>
                    <span class="flex text-[10px] font-bold uppercase tracking-wider text-slate-500 mr-9">
                        <span class="w-16 text-center">{{ __('Cant.') }}</span>
                        <span class="w-[8.5rem] text-center ml-2">{{ __('Descuento') }}</span>
                    </span>
                </div>
                <div id="pkm-lines" class="space-y-2"></div>
                <button type="button" onclick="addPackageLine()" class="mt-2 text-xs font-bold text-amber-500 hover:text-amber-400">
                    <i class="fa-solid fa-plus"></i> {{ __('Agregar otro paquete o servicio') }}
                </button>
            </div>

            <div class="flex items-center justify-end gap-2">
                <label for="pkm-disc-value" class="text-[10px] font-bold uppercase tracking-wider text-slate-500">{{ __('Descuento sobre el total') }}</label>
                <select id="pkm-disc-type" onchange="renderPackageSummary()" aria-label="{{ __('Tipo de descuento') }}"
                    class="w-14 bg-slate-950 border border-slate-800 rounded-lg px-1 py-2 text-sm text-slate-100 focus:outline-none focus:border-amber-500"><option value="percent">%</option><option value="amount">$</option></select>
                <input type="number" id="pkm-disc-value" min="0" step="0.01" placeholder="0" oninput="renderPackageSummary()"
                    class="w-20 bg-slate-950 border border-slate-800 rounded-lg px-2 py-2 text-sm text-right text-slate-100 focus:outline-none focus:border-amber-500">
                <span class="w-7"></span>
            </div>

            <div id="pkm-summary" class="rounded-xl border border-slate-800 bg-slate-950 px-4 py-3 text-xs space-y-1"></div>

            <div id="pkm-extra-fields" class="space-y-4">
                <div>
                    <label for="pkm-date" class="block text-[10px] font-bold uppercase tracking-wider text-slate-500 mb-1">{{ __('Fecha') }}</label>
                    <input type="date" id="pkm-date" class="w-full bg-slate-950 border border-slate-800 rounded-lg px-3 py-2 text-sm text-slate-100 focus:outline-none focus:border-amber-500">
                </div>
                <div>
                    <label for="pkm-notes" class="block text-[10px] font-bold uppercase tracking-wider text-slate-500 mb-1">{{ __('Notas') }}</label>
                    <input type="text" id="pkm-notes" maxlength="1000" class="w-full bg-slate-950 border border-slate-800 rounded-lg px-3 py-2 text-sm text-slate-100 focus:outline-none focus:border-amber-500">
                </div>
            </div>

            <div class="space-y-2">
                <label class="flex items-center gap-2 text-xs text-slate-300 cursor-pointer">
                    <input type="checkbox" id="pkm-print" checked class="accent-amber-500"> {{ __('Abrir la factura al guardar') }}
                </label>
                <label class="flex items-center gap-2 text-xs text-slate-300 cursor-pointer">
                    <input type="checkbox" id="pkm-pay" class="accent-amber-500"> {{ __('Registrar un pago a continuación') }}
                </label>
            </div>
        </div>

        <div class="flex justify-end gap-2 px-5 py-3 border-t border-slate-800 bg-slate-950/40">
            <button type="button" onclick="closePackageModal()" class="px-3 py-2 rounded-lg text-xs font-bold bg-slate-800 text-slate-200 hover:bg-slate-700">{{ __('Cancelar') }}</button>
            <button type="submit" id="pkm-save" class="px-4 py-2 rounded-lg text-xs font-bold bg-amber-500 text-slate-950 hover:bg-amber-600 disabled:opacity-50">
                <i class="fa-solid fa-file-invoice-dollar"></i> {{ __('Asignar y facturar') }}
            </button>
        </div>
    </form>
</div>
