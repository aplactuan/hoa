<?php

use App\Actions\LinkOwnerUser;
use App\Enums\RoleName;
use App\Models\DuesStatement;
use App\Models\MonthlyFeeRate;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Setting;
use App\Models\User;
use App\Services\AccountService;
use App\Services\BillingService;
use App\Services\PropertyRegistry;
use Database\Seeders\AccessSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

test('statement generation is idempotent and an unpaid month is penalized after its due date in the following month', function () {
    $this->travelTo(Carbon::parse('2026-11-23'));
    MonthlyFeeRate::factory()->create(['amount' => '1255.00', 'effective_from' => '2026-10-01']);
    $property = Property::factory()->create();
    $settings = Setting::current();
    $settings->update(['penalty_percent' => '2.00', 'due_day' => 15]);
    $billing = app(BillingService::class);

    expect($billing->generatePeriod(2026, 10))->toBe(1)
        ->and($billing->generatePeriod(2026, 10))->toBe(0)
        ->and($billing->generatePeriod(2026, 11))->toBe(1);

    $statements = DuesStatement::query()->where('property_id', $property->id)->orderBy('due_on')->get();
    expect($statements)->toHaveCount(2)
        ->and($statements[0]->regular)->toBe('1255.00')
        ->and($statements[0]->due_on->toDateString())->toBe('2026-11-15')
        ->and($statements[0]->penalty)->toBe('25.10')
        ->and($statements[1]->previous_balance)->toBe('1255.00')
        ->and($statements[1]->penalty)->toBe('0.00');
    expect(app(AccountService::class)->summary($property)['outstanding_cents'])->toBe(253510);
});

test('payment allocates oldest first and approved void restores the balance', function () {
    $this->travelTo(Carbon::parse('2026-11-20'));
    MonthlyFeeRate::factory()->create(['amount' => '1000.00', 'effective_from' => '2026-10-01']);
    $property = Property::factory()->create();
    $billing = app(BillingService::class);
    $billing->generatePeriod(2026, 10);
    $billing->generatePeriod(2026, 11);

    $payment = $billing->recordPayment($property, [
        'amount' => '500.00',
        'paid_on' => '2026-11-20',
        'method' => 'Cash',
    ]);

    expect($payment->or_no)->toBe('OR-000001')
        ->and($payment->allocations)->toHaveCount(1)
        ->and($payment->allocations[0]->allocatable->due_on->toDateString())->toBe('2026-11-15');
    expect(app(AccountService::class)->summary($property)['outstanding_cents'])->toBe(152000);

    $treasurer = User::factory()->create();
    $administrator = User::factory()->create();
    $billing->requestVoid($payment, 'Wrong amount', $treasurer->id);
    $billing->approveVoid($payment->fresh(), $administrator->id);

    expect(app(AccountService::class)->summary($property)['outstanding_cents'])->toBe(202000);
});

test('advance payment becomes credit and is applied to the next statement', function () {
    $this->travelTo(Carbon::parse('2026-10-20'));
    MonthlyFeeRate::factory()->create(['amount' => '100.00', 'effective_from' => '2026-10-01']);
    $property = Property::factory()->create();
    $billing = app(BillingService::class);
    $billing->generatePeriod(2026, 10);

    $payment = $billing->recordPayment($property, [
        'amount' => '150.00',
        'paid_on' => '2026-10-20',
        'method' => 'Cash',
    ]);

    expect(app(AccountService::class)->summary($property)['credit_cents'])->toBe(5000);
    $billing->generatePeriod(2026, 11);
    expect($payment->fresh()->allocations)->toHaveCount(2)
        ->and(app(AccountService::class)->summary($property)['outstanding_cents'])->toBe(5000);
});

function ownProperty(Property $property, string $name, string $startedOn = '2026-01-01'): Owner
{
    return app(PropertyRegistry::class)->transferOwnership($property, [
        'name' => $name,
        'ownership_type' => 'Sole Owner',
        'started_on' => $startedOn,
    ]);
}

function treasurer(): User
{
    $treasurer = User::factory()->create();
    $treasurer->assignRole(RoleName::Treasurer);

    return $treasurer;
}

test('treasurer can record a payment for a homeowner through Livewire and office staff cannot', function () {
    $this->seed(AccessSeeder::class);
    $property = Property::factory()->create();
    $owner = ownProperty($property, 'Maria Santos');
    $staff = User::factory()->create();
    $staff->assignRole(RoleName::OfficeStaff);

    Livewire::actingAs(treasurer())->test('pages::payments')
        ->set('ownerId', (string) $owner->id)
        ->set('amount', '250.00')
        ->set('paidOn', now()->toDateString())
        ->call('save')
        ->assertHasNoErrors();

    $payment = $property->payments()->sole();
    expect($payment->amount)->toBe('250.00')
        ->and($payment->owner_id)->toBe($owner->id);
    Livewire::actingAs($staff)->test('pages::payments')->call('save')->assertForbidden();
});

test('a non-cash payment without a reference number and a back-dated payment without remarks are both posted', function () {
    $this->seed(AccessSeeder::class);
    $this->travelTo(Carbon::parse('2026-12-01'));
    $owner = ownProperty(Property::factory()->create(), 'Maria Santos');

    Livewire::actingAs(treasurer())->test('pages::payments')
        ->set('ownerId', (string) $owner->id)
        ->set('amount', '100.00')
        ->set('method', 'Bank Transfer')
        ->set('paidOn', '2026-06-01')
        ->call('save')
        ->assertHasNoErrors();

    $payment = Payment::query()->sole();
    expect($payment->status)->toBe('Posted')
        ->and($payment->reference_no)->toBeNull()
        ->and($payment->remarks)->toBeNull();
});

test('the homeowner list shows one entry per account and records against the billing property', function () {
    $this->seed(AccessSeeder::class);
    $user = User::factory()->create();
    $firstLot = Property::factory()->create();
    $secondLot = Property::factory()->create();
    $billingOwner = app(LinkOwnerUser::class)->handle($user, ownProperty($firstLot, 'Juan Dela Cruz'));
    app(LinkOwnerUser::class)->handle($user, ownProperty($secondLot, 'Juan Dela Cruz'));
    $firstNamesake = Property::factory()->create();
    $secondNamesake = Property::factory()->create();
    ownProperty($firstNamesake, 'Ana Reyes');
    ownProperty($secondNamesake, 'Ana Reyes');
    Property::factory()->create();

    $component = Livewire::actingAs(treasurer())->test('pages::payments');

    expect(array_column($component->instance()->payers, 'label'))->toBe([
        'Ana Reyes ('.$firstNamesake->code.')',
        'Ana Reyes ('.$secondNamesake->code.')',
        'Juan Dela Cruz',
    ]);

    $component->set('ownerId', (string) $billingOwner->id)
        ->set('amount', '100.00')
        ->call('save')
        ->assertHasNoErrors();

    expect($firstLot->payments()->sole()->owner_id)->toBe($billingOwner->id)
        ->and($secondLot->payments()->exists())->toBeFalse();
});

test('a payment cannot be recorded for a former owner', function () {
    $this->seed(AccessSeeder::class);
    $property = Property::factory()->create();
    $formerOwner = ownProperty($property, 'Maria Santos', '2025-01-01');
    ownProperty($property, 'Pedro Cruz');

    Livewire::actingAs(treasurer())->test('pages::payments')
        ->set('ownerId', (string) $formerOwner->id)
        ->set('amount', '100.00')
        ->call('save')
        ->assertHasErrors(['ownerId' => 'exists']);

    expect(Payment::query()->exists())->toBeFalse();
});

test('payments list who paid even after the property changes hands', function () {
    $this->seed(AccessSeeder::class);
    $property = Property::factory()->create();
    ownProperty($property, 'Maria Santos');
    $payment = app(BillingService::class)->recordPayment($property, ['amount' => '100.00', 'method' => 'Cash', 'paid_on' => now()->toDateString()]);
    ownProperty($property, 'Pedro Cruz', now()->toDateString());

    Livewire::actingAs(treasurer())->test('pages::payments')
        ->assertSeeHtmlInOrder([$payment->or_no.'</a></td>', '<td class="p-3">Maria Santos</td>'])
        ->assertDontSeeHtml('<td class="p-3">Pedro Cruz</td>');
});

test('a security guard cannot load billing screens', function () {
    $this->seed(AccessSeeder::class);
    $guard = User::factory()->create();
    $guard->assignRole(RoleName::SecurityGuard);

    $this->actingAs($guard)->get(route('statements.index'))->assertForbidden();
    $this->actingAs($guard)->get(route('receipts.index'))->assertForbidden();
    $this->actingAs($guard)->get(route('charges.index'))->assertForbidden();
});

test('credits and waivers cannot erase payments or exceed an open balance', function () {
    $this->travelTo(Carbon::parse('2026-10-20'));
    MonthlyFeeRate::factory()->create(['amount' => '1000.00', 'effective_from' => '2026-10-01']);
    $property = Property::factory()->create();
    $billing = app(BillingService::class);
    $billing->generatePeriod(2026, 10);
    $statement = $property->statements()->sole();

    expect(fn () => $billing->requestAdjustment($statement, '1000.01', 'Correction', 1))
        ->toThrow(ValidationException::class);

    $charge = $billing->createCharge($property, 'Permit', '100.00', '2026-12-01');
    $billing->recordPayment($property, ['amount' => '1050.00', 'method' => 'Cash', 'paid_on' => now()->toDateString()]);

    expect(fn () => $billing->requestWaiver($charge->fresh(), 'Forgive balance', 1))
        ->toThrow(ValidationException::class);
});
