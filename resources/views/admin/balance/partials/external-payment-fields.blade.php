{{-- Credit only: a payment the client made outside the system (bank, bKash, cash...).
     Needs an Alpine `operation` in scope, unless $creditOnly (form is always a credit).
     Both fields optional. --}}
@php($creditOnly = $creditOnly ?? false)
<div @unless($creditOnly) x-show="operation === 'credit'" x-cloak @endunless class="grid grid-cols-1 sm:grid-cols-2 gap-3 {{ $class ?? 'mb-4' }}">
    <div>
        <label for="paid_at" class="form-label">Payment date &amp; time</label>
        <input type="datetime-local" id="paid_at" name="paid_at" value="{{ old('paid_at') }}"
               max="{{ now()->format('Y-m-d\TH:i') }}" class="form-input" @unless($creditOnly) :disabled="operation !== 'credit'" @endunless>
        <p class="form-hint">When the client paid</p>
        <x-input-error :messages="$errors->get('paid_at')" class="mt-1" />
    </div>
    <div>
        <label for="payment_reference" class="form-label">Transaction ID</label>
        <input type="text" id="payment_reference" name="payment_reference" value="{{ old('payment_reference') }}" maxlength="100"
               class="form-input font-mono" placeholder="e.g. 9KF3A2B7XQ" @unless($creditOnly) :disabled="operation !== 'credit'" @endunless>
        <p class="form-hint">Bank / bKash / Nagad reference</p>
        <x-input-error :messages="$errors->get('payment_reference')" class="mt-1" />
    </div>
</div>
