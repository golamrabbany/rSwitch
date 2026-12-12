{{-- Shown once, right after create or a password change. $secrets = ['name' => ..., 'block' => "KEY=value\n..."] --}}
<div class="mb-4 rounded-xl border-2 border-amber-400 bg-amber-50 p-4" x-data="{ copied: false }">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <p class="font-semibold text-amber-900">Values for {{ $secrets['name'] }} — shown only this once</p>
            <p class="text-sm text-amber-800">Put these lines in the KYC server's <code>.env</code>, then run <code>php artisan config:cache</code> there. rSwitch cannot show the password again; if it is lost, set a new one.</p>
        </div>
        <button type="button" class="btn-secondary"
                @click="navigator.clipboard.writeText($refs.block.innerText).then(() => { copied = true; setTimeout(() => copied = false, 2000) })">
            <span x-text="copied ? 'Copied' : 'Copy'">Copy</span>
        </button>
    </div>
    <pre x-ref="block" class="mt-3 overflow-x-auto rounded-lg bg-white p-3 text-sm font-mono text-gray-900 border border-amber-200">{{ $secrets['block'] }}</pre>
</div>
