<?php

use App\Models\Payment;
use App\Models\Property;
use App\Services\BillingService;
use App\Services\OwnerAccounts;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Payments')] class extends Component
{
    use WithPagination;

    public string $ownerId = '';
    public string $amount = '';
    public string $paidOn = '';
    public string $method = 'Cash';
    public string $referenceNo = '';
    public string $remarks = '';
    public string $voidReason = '';
    public ?int $selectedPaymentId = null;

    public function mount(): void
    {
        $this->authorize('viewAny', Payment::class);
        $this->paidOn = now()->toDateString();
    }

    #[Computed]
    public function payments()
    {
        return Payment::query()->with(['owner', 'property.currentOwner'])->latest('paid_on')->paginate(20);
    }

    /**
     * Homeowners the treasurer can record a payment for, one per account. Names shared by two accounts show their properties.
     *
     * @return list<array{id: int, label: string}>
     */
    #[Computed]
    public function payers(): array
    {
        $payers = app(OwnerAccounts::class)->payers();
        $nameCounts = array_count_values(array_map(fn (array $payer): string => mb_strtolower($payer['owner']->name), $payers));

        return array_map(fn (array $payer): array => [
            'id' => $payer['owner']->id,
            'label' => $nameCounts[mb_strtolower($payer['owner']->name)] > 1
                ? $payer['owner']->name.' ('.implode(', ', $payer['property_codes']).')'
                : $payer['owner']->name,
        ], $payers);
    }

    public function save(BillingService $billing): void
    {
        $this->authorize('create', Payment::class);
        $data = $this->validate([
            'ownerId' => ['required', 'integer', Rule::exists('properties', 'current_owner_id')->whereNull('deleted_at')],
            'amount' => ['required', 'numeric', 'gt:0'],
            'paidOn' => ['required', 'date', 'before_or_equal:today'],
            'method' => ['required', Rule::in(['Cash', 'Check', 'GCash', 'Maya', 'Bank Transfer'])],
            'referenceNo' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);
        $property = Property::query()->where('current_owner_id', $data['ownerId'])->orderBy('id')->firstOrFail();
        $billing->recordPayment($property, [
            'amount' => $data['amount'],
            'paid_on' => $data['paidOn'],
            'method' => $data['method'],
            'reference_no' => $data['referenceNo'] ?: null,
            'remarks' => $data['remarks'] ?: null,
        ], auth()->id());
        $this->reset(['ownerId', 'amount', 'referenceNo', 'remarks']);
        unset($this->payments);
        Flux::toast(variant: 'success', text: __('Payment recorded.'));
    }

    public function requestVoid(BillingService $billing): void
    {
        $payment = Payment::query()->findOrFail($this->selectedPaymentId);
        $this->authorize('requestVoid', $payment);
        $this->validate(['voidReason' => ['required', 'string', 'max:2000']]);
        $billing->requestVoid($payment, $this->voidReason, auth()->id());
        $this->reset(['selectedPaymentId', 'voidReason']);
        unset($this->payments);
        Flux::toast(variant: 'success', text: __('Void requested.'));
    }

    public function approveVoid(int $id, BillingService $billing): void
    {
        $payment = Payment::query()->findOrFail($id);
        $this->authorize('approveVoid', $payment);
        $billing->approveVoid($payment, auth()->id());
        unset($this->payments);
        Flux::toast(variant: 'success', text: __('Payment voided.'));
    }
};
?>

<div>
    <div class="flex flex-col gap-6">
        <x-page-header title="Payments" subtitle="Record office payments and official receipt numbers." />
        @can('create', App\Models\Payment::class)
            <flux:card><form wire:submit="save" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3"><div class="text-sm">
                    <label for="payer-search">Homeowner</label>
                    <div wire:ignore class="relative" x-data="{
                        payers: @js($this->payers),
                        selected: $wire.entangle('ownerId'),
                        query: '',
                        open: false,
                        active: 0,
                        init() {
                            this.query = this.labelFor(this.selected);
                            this.$watch('selected', (value) => {
                                if (value) {
                                    this.query = this.labelFor(value);
                                } else if (! this.open) {
                                    this.query = '';
                                }
                            });
                        },
                        labelFor(id) {
                            return this.payers.find((payer) => String(payer.id) === String(id))?.label ?? '';
                        },
                        get matches() {
                            const terms = this.query.toLowerCase().split(/\s+/).filter(Boolean);

                            return this.payers.filter((payer) => terms.every((term) => payer.label.toLowerCase().includes(term))).slice(0, 50);
                        },
                        search() {
                            this.selected = '';
                            this.open = true;
                            this.active = 0;
                        },
                        move(step) {
                            this.open = true;
                            this.active = Math.min(Math.max(this.active + step, 0), this.matches.length - 1);
                            this.$nextTick(() => document.getElementById('payer-option-' + this.active)?.scrollIntoView({ block: 'nearest' }));
                        },
                        choose(payer) {
                            if (! payer) {
                                return;
                            }

                            this.selected = String(payer.id);
                            this.query = payer.label;
                            this.open = false;
                        },
                        close() {
                            this.open = false;
                            this.query = this.labelFor(this.selected) || this.query;
                        },
                    }" @click.outside="close()">
                        <input id="payer-search" type="text" autocomplete="off" placeholder="Type a homeowner name" role="combobox" aria-controls="payer-options" :aria-expanded="open" :aria-activedescendant="open && matches.length ? 'payer-option-' + active : null" x-model="query" @input="search()" @focus="open = true" @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)" @keydown.enter="if (open) { $event.preventDefault(); choose(matches[active]); }" @keydown.escape="close()" @keydown.tab="close()" class="block w-full rounded-lg border border-zinc-300 bg-white p-2 dark:border-zinc-700 dark:bg-zinc-900" />
                        <ul id="payer-options" role="listbox" x-show="open" style="display: none;" class="absolute z-20 mt-1 max-h-60 w-full overflow-auto rounded-lg border border-zinc-200 bg-white py-1 shadow-lg dark:border-zinc-700 dark:bg-zinc-900">
                            <template x-for="(payer, index) in matches" :key="payer.id">
                                <li :id="'payer-option-' + index" role="option" :aria-selected="String(payer.id) === String(selected)" @mousedown.prevent="choose(payer)" @mouseenter="active = index" :class="index === active ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-900/40 dark:text-emerald-200' : ''" class="cursor-pointer px-3 py-2" x-text="payer.label"></li>
                            </template>
                            <li x-show="matches.length === 0" class="px-3 py-2 text-zinc-500">No homeowner found.</li>
                        </ul>
                    </div>
                    <flux:error name="ownerId" />
                </div><flux:input label="Amount" type="number" step="0.01" wire:model="amount" /><flux:input label="Payment date" type="date" wire:model="paidOn" /><label class="text-sm">Method<select wire:model="method" class="block w-full rounded-lg border border-zinc-300 bg-white p-2 dark:border-zinc-700 dark:bg-zinc-900">@foreach (['Cash', 'Check', 'GCash', 'Maya', 'Bank Transfer'] as $option)<option>{{ $option }}</option>@endforeach</select></label><flux:input label="Reference number (optional)" wire:model="referenceNo" /><flux:input label="Remarks (optional)" wire:model="remarks" /><flux:error name="remarks" /><flux:button type="submit" variant="primary">Record payment</flux:button></form></flux:card>
        @endcan
        <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700"><table class="w-full text-left text-sm"><thead class="bg-zinc-50 dark:bg-zinc-900"><tr><th class="p-3">OR</th><th class="p-3">Paid by</th><th class="p-3">Date</th><th class="p-3">Amount</th><th class="p-3">Method</th><th class="p-3">Status</th><th class="p-3"></th></tr></thead><tbody>
            @forelse ($this->payments as $payment)
                <tr wire:key="payment-{{ $payment->id }}" class="border-t border-zinc-200 dark:border-zinc-700"><td class="p-3"><a href="{{ route('receipts.print', $payment) }}" target="_blank" class="text-emerald-700 hover:underline dark:text-emerald-400">{{ $payment->or_no }}</a></td><td class="p-3">{{ $payment->owner?->name ?? $payment->property->currentOwner?->name ?? 'No owner' }}</td><td class="p-3">{{ $payment->paid_on->toDateString() }}</td><td class="p-3">₱{{ $payment->amount }}</td><td class="p-3">{{ $payment->method }}</td><td class="p-3"><x-status-pill :label="$payment->status" /></td><td class="p-3">@can('approveVoid', $payment) @if ($payment->status === 'Void Requested')<flux:button size="sm" wire:click="approveVoid({{ $payment->id }})">Approve void</flux:button>@endif @endcan</td></tr>
            @empty <tr><td colspan="7" class="p-6 text-center">No payments yet.</td></tr> @endforelse
        </tbody></table></div>
        {{ $this->payments->links() }}
        @can('create', App\Models\Payment::class)
            <flux:card><form wire:submit="requestVoid" class="flex flex-wrap items-end gap-3"><label class="text-sm">Payment<select wire:model="selectedPaymentId" class="block rounded-lg border border-zinc-300 bg-white p-2 dark:border-zinc-700 dark:bg-zinc-900"><option value="">Select</option>@foreach ($this->payments as $payment) @if ($payment->status === 'Posted')<option value="{{ $payment->id }}">{{ $payment->or_no }}</option>@endif @endforeach</select></label><flux:input label="Reason" wire:model="voidReason" /><flux:button type="submit">Request void</flux:button></form></flux:card>
        @endcan
    </div>
</div>
