{{-- Source picker (MFS / Bank / Cash / Adjustment) + payment details for credits.
     Params: $creditOnly (form is always a credit; else needs an Alpine `operation`),
             $withAdjustments (show the Adjustment group; admins only).
     Posts: source, payer_account, payment_reference, paid_at. --}}
@php
    $creditOnly = $creditOnly ?? false;
    $withAdjustments = $withAdjustments ?? true;
    $groups = \App\Support\PaymentSources::groups($withAdjustments);
    $oldSource = (string) old('source', '');
    $oldGroup = \App\Support\PaymentSources::groupOf($oldSource) ?? '';
    $isCredit = $creditOnly ? 'true' : "operation === 'credit'";
    $icons = [
        'mfs' => 'M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z',
        'bank' => 'M3 10h18M5 10v8m4-8v8m6-8v8m4-8v8M3 21h18M12 3l9 5H3l9-5z',
        'cash' => 'M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z',
        'adjustment' => 'M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4',
    ];
@endphp
<div x-data="{
        group: @js($oldGroup),
        source: @js($oldSource),
        items: @js(array_map(fn ($g) => $g['items'], $groups)),
        pick(g) {
            this.group = g;
            const keys = Object.keys(this.items[g]);
            this.source = keys.length === 1 ? keys[0] : (keys.includes(this.source) ? this.source : '');
        },
        get needsAccount() { return this.group === 'mfs' || this.group === 'bank'; },
     }" class="{{ $class ?? 'mb-4' }} space-y-3">

    <div>
        <label class="form-label">Source</label>
        <div class="grid gap-2" style="grid-template-columns: repeat({{ count($groups) }}, minmax(0, 1fr))">
            @foreach($groups as $g => $def)
                <button type="button" @click="pick(@js($g))"
                        :class="group === @js($g) ? 'border-indigo-500 bg-indigo-50 text-indigo-700 ring-1 ring-indigo-500' : 'border-gray-200 text-gray-600 hover:border-gray-300 hover:bg-gray-50'"
                        class="flex items-center justify-center gap-1.5 rounded-lg border px-2 py-2 text-sm font-medium transition-colors">
                    <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="{{ $icons[$g] }}"/></svg>
                    {{ $def['label'] }}
                </button>
            @endforeach
        </div>
        <input type="hidden" name="source" :value="source">

        @isset($groups['mfs'])
            <div x-show="group === 'mfs'" x-cloak class="mt-2 flex flex-wrap gap-2">
                @foreach($groups['mfs']['items'] as $key => $name)
                    <button type="button" @click="source = @js($key)"
                            :class="source === @js($key) ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white text-gray-700 border-gray-200 hover:border-gray-300'"
                            class="rounded-full border px-3 py-1 text-sm font-medium transition-colors">{{ $name }}</button>
                @endforeach
            </div>
        @endisset
        @isset($groups['bank'])
            <select x-show="group === 'bank'" x-cloak x-model="source" class="form-input mt-2">
                <option value="">Select bank…</option>
                @foreach($groups['bank']['items'] as $key => $name)
                    <option value="{{ $key }}">{{ $name }}</option>
                @endforeach
            </select>
        @endisset
        @isset($groups['adjustment'])
            <select x-show="group === 'adjustment'" x-cloak x-model="source" class="form-input mt-2">
                <option value="">Select reason…</option>
                @foreach($groups['adjustment']['items'] as $key => $name)
                    <option value="{{ $key }}">{{ $name }}</option>
                @endforeach
            </select>
        @endisset
        <x-input-error :messages="$errors->get('source')" class="mt-1" />
    </div>

    {{-- Payment details: credits that are real payments --}}
    <div x-show="{{ $isCredit }} && group && group !== 'adjustment'" x-cloak class="rounded-lg border border-gray-200 bg-gray-50 p-3 space-y-3">
        <div x-show="needsAccount">
            <label for="payer_account" class="form-label" x-text="group === 'mfs' ? 'Paid from (mobile number)' : 'Paid from (account number)'"></label>
            <input type="text" id="payer_account" name="payer_account" value="{{ old('payer_account') }}" maxlength="30"
                   :inputmode="group === 'mfs' ? 'numeric' : 'text'" :placeholder="group === 'mfs' ? '01XXXXXXXXX' : 'Account number'"
                   :disabled="!({{ $isCredit }}) || !needsAccount" :required="({{ $isCredit }}) && needsAccount"
                   class="form-input font-mono">
            <x-input-error :messages="$errors->get('payer_account')" class="mt-1" />
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div>
                <label for="payment_reference" class="form-label" x-text="group === 'cash' ? 'Receipt no.' : 'Transaction ID'"></label>
                <input type="text" id="payment_reference" name="payment_reference" value="{{ old('payment_reference') }}" maxlength="100"
                       :placeholder="group === 'cash' ? 'Optional' : 'e.g. 9KF3A2B7XQ'" :disabled="!({{ $isCredit }})"
                       class="form-input font-mono">
                <x-input-error :messages="$errors->get('payment_reference')" class="mt-1" />
            </div>
            <div>
                <label for="paid_at" class="form-label">Paid on</label>
                <input type="datetime-local" id="paid_at" name="paid_at" value="{{ old('paid_at') }}"
                       max="{{ now()->format('Y-m-d\TH:i') }}" :disabled="!({{ $isCredit }})" class="form-input">
                <x-input-error :messages="$errors->get('paid_at')" class="mt-1" />
            </div>
        </div>
    </div>
</div>
