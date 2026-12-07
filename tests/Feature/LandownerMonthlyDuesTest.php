<?php

use App\Actions\ChargeMembershipFee;
use App\Actions\LinkOwnerUser;
use App\Enums\DiscountType;
use App\Models\AdvancePaymentPromo;
use App\Models\Charge;
use App\Models\ChargeType;
use App\Models\DuesStatement;
use App\Models\MonthlyFeeRate;
use App\Models\Property;
use App\Models\PropertyType;
use App\Models\Setting;
use App\Models\User;
use App\Services\AccountService;
use App\Services\BillingService;
use App\Services\DashboardService;
use App\Services\PropertyRegistry;
use App\Services\StatementOfAccount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    $this->travelTo(Carbon::parse('2025-03-20'));
    MonthlyFeeRate::factory()->create(['amount' => '500.00', 'effective_from' => '2025-01-01']);
    Setting::current()->update(['due_day' => 10, 'grace_days' => 0, 'penalty_percent' => '0.00', 'membership_fee' => '0.00']);
    $this->lotType = PropertyType::factory()->create(['name' => 'Lot']);
    $this->houseType = PropertyType::factory()->create(['name' => 'House']);
});

function duesStatement(Property $property, int $year, int $month): DuesStatement
{
    return $property->statements()->whereHas('billingPeriod', fn ($query) => $query->where('year', $year)->where('month', $month))->sole();
}

function giveOwner(Property $property, User $user): void
{
    $owner = app(PropertyRegistry::class)->transferOwnership($property, [
        'first_name' => 'Juan',
        'last_name' => 'Dela Cruz',
        'ownership_type' => 'Sole Owner',
        'started_on' => '2025-01-01',
    ]);
    app(LinkOwnerUser::class)->handle($user, $owner);
}

test('lot owners are not charged monthly dues and everyone else still is', function () {
    $lot = Property::factory()->create(['property_type_id' => $this->lotType->id]);
    $house = Property::factory()->create(['property_type_id' => $this->houseType->id]);
    $townhouse = Property::factory()->create(['property_type_id' => PropertyType::factory()->create(['name' => 'Townhouse'])->id]);
    $unclassified = Property::factory()->create();

    app(BillingService::class)->generatePeriod(2025, 3);

    expect(duesStatement($lot, 2025, 3)->regular)->toBe('0.00')
        ->and(duesStatement($house, 2025, 3)->regular)->toBe('500.00')
        ->and(duesStatement($townhouse, 2025, 3)->regular)->toBe('500.00')
        ->and(duesStatement($unclassified, 2025, 3)->regular)->toBe('500.00');
});

test('an owner of a house and a lot still pays the flat monthly dues once', function () {
    $user = User::factory()->create();
    $lot = Property::factory()->create(['property_type_id' => $this->lotType->id]);
    $house = Property::factory()->create(['property_type_id' => $this->houseType->id]);
    giveOwner($lot, $user);
    giveOwner($house, $user);

    app(BillingService::class)->generatePeriod(2025, 3);

    expect($lot->id)->toBeLessThan($house->id)
        ->and(duesStatement($lot, 2025, 3)->regular)->toBe('500.00')
        ->and(duesStatement($house, 2025, 3)->regular)->toBe('0.00');
});

test('an owner of only lots is not charged on any of them', function () {
    $user = User::factory()->create();
    $first = Property::factory()->create(['property_type_id' => $this->lotType->id]);
    $second = Property::factory()->create(['property_type_id' => $this->lotType->id]);
    giveOwner($first, $user);
    giveOwner($second, $user);

    app(BillingService::class)->generatePeriod(2025, 3);

    expect(duesStatement($first, 2025, 3)->regular)->toBe('0.00')
        ->and(duesStatement($second, 2025, 3)->regular)->toBe('0.00');
});

test('a landowner is not overdue for new monthly dues, while a special assessment still stands', function () {
    $lot = Property::factory()->create(['property_type_id' => $this->lotType->id]);
    $billing = app(BillingService::class);
    $billing->generatePeriod(2025, 1);
    $billing->createCharge($lot, 'Special assessment', '75.00', '2025-02-01');

    $summary = app(AccountService::class)->summary($lot);
    $account = app(StatementOfAccount::class)->forProperties(Property::query()->whereKey($lot->id)->get());

    expect($summary)->toMatchArray([
        'outstanding_cents' => 7500,
        'overdue_months' => 0,
        'standing' => 'Good Standing',
    ])->and(collect($account['months'])->pluck('month'))->not->toContain('Jan 2025')
        ->and($account['overdue_cents'])->toBe(0)
        ->and($account['balance_cents'])->toBe(7500)
        ->and($account['charges'][0]['label'])->toBe('Special assessment')
        ->and($account['rules'])->toContain('Landowners are not charged monthly dues');
});

test('generating a later month keeps unpaid landowner dues, and a rebuild removes them', function () {
    $land = Property::factory()->create(['property_type_id' => $this->houseType->id]);
    $home = Property::factory()->create(['property_type_id' => $this->houseType->id]);
    app(PropertyRegistry::class)->transferOwnership($land, [
        'first_name' => 'Lina',
        'last_name' => 'Lot',
        'ownership_type' => 'Sole Owner',
        'started_on' => '2025-01-01',
    ]);
    app(PropertyRegistry::class)->transferOwnership($home, [
        'first_name' => 'Hugo',
        'last_name' => 'House',
        'ownership_type' => 'Sole Owner',
        'started_on' => '2025-01-01',
    ]);
    $billing = app(BillingService::class);
    $billing->generatePeriod(2025, 1);
    $january = duesStatement($land, 2025, 1);

    $land->update(['property_type_id' => $this->lotType->id]);
    $billing->generatePeriod(2025, 2);

    expect(duesStatement($land, 2025, 1)->id)->toBe($january->id)
        ->and(duesStatement($land, 2025, 1)->regular)->toBe('500.00')
        ->and(duesStatement($land, 2025, 2)->regular)->toBe('0.00')
        ->and(app(AccountService::class)->summary($land)['overdue_months'])->toBe(1)
        ->and(app(AccountService::class)->summary($land)['outstanding_cents'])->toBe(
            app(AccountService::class)->statementBalanceCents(duesStatement($land, 2025, 1))
        );

    Setting::current()->update(['membership_fee' => '1000.00']);
    ChargeType::factory()->create(['name' => 'Membership Fee']);
    $summary = $billing->rebuildAccounts(CarbonImmutable::parse('2025-01-01'), '800.00');

    expect($summary['landowner_months_wiped'])->toBe(1)
        ->and($summary['landowner_dues_removed_cents'])->toBe(50000)
        ->and(duesStatement($land, 2025, 1)->id)->toBe($january->id)
        ->and(duesStatement($land, 2025, 1)->regular)->toBe('0.00')
        ->and(duesStatement($land, 2025, 1)->penalty)->toBe('0.00')
        ->and(duesStatement($land, 2025, 2)->regular)->toBe('0.00')
        ->and(duesStatement($land, 2025, 3)->regular)->toBe('0.00')
        ->and(duesStatement($home, 2025, 1)->regular)->toBe('800.00')
        ->and(duesStatement($home, 2025, 3)->regular)->toBe('800.00')
        ->and(Charge::query()->where('property_id', $land->id)->where('description', ChargeMembershipFee::DESCRIPTION)->sole()->amount)->toBe('1000.00')
        ->and(Charge::query()->where('property_id', $home->id)->where('description', ChargeMembershipFee::DESCRIPTION)->sole()->amount)->toBe('1000.00');
});

test('the dashboard does not treat a landowner as owing monthly dues', function () {
    $lot = Property::factory()->create(['property_type_id' => $this->lotType->id, 'status' => 'Vacant']);
    $house = Property::factory()->create(['property_type_id' => $this->houseType->id, 'status' => 'Occupied']);
    $billing = app(BillingService::class);
    $billing->generatePeriod(2025, 1);
    $billing->generatePeriod(2025, 3);
    $billing->createCharge($lot, 'Special assessment', '75.00', '2025-02-01');
    $billing->recordPayment($house, ['amount' => '1000.00', 'paid_on' => '2025-03-20', 'method' => 'Cash']);

    $overview = app(DashboardService::class)->overview();
    $accounts = collect($overview['top_arrears'])->keyBy(fn (array $account): int => $account['property']->id);

    expect($accounts[$lot->id]['summary'])->toMatchArray([
        'outstanding_cents' => 7500,
        'overdue_months' => 0,
        'standing' => 'Good Standing',
    ])->and($accounts[$house->id]['summary'])->toMatchArray([
        'outstanding_cents' => 0,
        'overdue_months' => 0,
        'standing' => 'Good Standing',
    ])->and($overview['outstanding_cents'])->toBe(7500)
        ->and($overview['collection_percent'])->toBe(100.0)
        ->and($overview['good_standing'])->toBe(2);
});

test('a prepayment promo does not ask a landowner to cover monthly dues that will not be billed', function () {
    AdvancePaymentPromo::factory()->create([
        'discount_type' => DiscountType::Fixed,
        'discount_value' => '500.00',
        'pay_by' => '2025-04-05',
        'covers_from' => '2025-01-01',
        'covers_to' => '2025-12-01',
    ]);
    $lot = Property::factory()->create(['property_type_id' => $this->lotType->id]);
    $house = Property::factory()->create(['property_type_id' => $this->houseType->id]);

    $landAccount = app(StatementOfAccount::class)->forProperties(Property::query()->whereKey($lot->id)->get());
    $homeAccount = app(StatementOfAccount::class)->forProperties(Property::query()->whereKey($house->id)->get());

    expect($landAccount['promos'][0]['required_cents'])->toBe(0)
        ->and($homeAccount['promos'][0]['required_cents'])->toBe(550000)
        ->and($homeAccount['rules'])->toContain('Monthly dues ₱500.00');
});

test('a rebuild clears unpaid landowner dues and penalties and leaves a paid month with its receipt', function () {
    Setting::current()->update(['penalty_percent' => '3.00']);
    $land = Property::factory()->create(['property_type_id' => $this->houseType->id]);
    $home = Property::factory()->create(['property_type_id' => $this->houseType->id]);
    $billing = app(BillingService::class);
    $accounts = app(AccountService::class);

    $this->travelTo(Carbon::parse('2025-01-20'));
    $billing->generatePeriod(2025, 1);
    $payment = $billing->recordPayment($land, ['amount' => '500.00', 'paid_on' => '2025-01-20', 'method' => 'Cash']);

    $this->travelTo(Carbon::parse('2025-03-20'));
    $billing->generatePeriod(2025, 2);
    $billing->generatePeriod(2025, 3);
    $charge = $billing->createCharge($land, 'Special assessment', '200.00', '2025-02-01');
    $land->update(['property_type_id' => $this->lotType->id]);

    $this->travelTo(Carbon::parse('2025-05-20'));
    $summary = $billing->rebuildAccounts(CarbonImmutable::parse('2025-01-01'));
    $january = duesStatement($land, 2025, 1);
    $payment->refresh()->load('allocations');

    expect($summary['landowner_months_wiped'])->toBe(2)
        ->and($summary['landowner_dues_removed_cents'])->toBe(100000)
        ->and($january->regular)->toBe('500.00')
        ->and($january->penalty)->toBe('0.00')
        ->and($accounts->statementBalanceCents($january))->toBe(0)
        ->and(duesStatement($land, 2025, 2)->regular)->toBe('0.00')
        ->and(duesStatement($land, 2025, 2)->penalty)->toBe('0.00')
        ->and(duesStatement($land, 2025, 3)->regular)->toBe('0.00')
        ->and(duesStatement($land, 2025, 3)->penalty)->toBe('0.00')
        ->and($payment->allocations)->toHaveCount(1)
        ->and($payment->allocations->first()->allocatable_id)->toBe($january->id)
        ->and($payment->allocations->first()->amount)->toBe('500.00')
        ->and($charge->fresh()->amount)->toBe('200.00')
        ->and($accounts->chargeBalanceCents($charge->fresh()))->toBe(20000)
        ->and($accounts->summary($land))->toMatchArray([
            'outstanding_cents' => 20000,
            'credit_cents' => 0,
            'overdue_months' => 0,
            'standing' => 'Good Standing',
        ])
        ->and(duesStatement($home, 2025, 2)->regular)->toBe('500.00')
        ->and(duesStatement($home, 2025, 2)->penalty)->not->toBe('0.00');

    expect($billing->rebuildAccounts(CarbonImmutable::parse('2025-01-01'))['landowner_months_wiped'])->toBe(0);

    $this->travelTo(Carbon::parse('2025-08-20'));
    $billing->recalculateAll();

    expect(duesStatement($land, 2025, 1)->regular)->toBe('500.00')
        ->and(duesStatement($land, 2025, 1)->penalty)->toBe('0.00')
        ->and(duesStatement($land, 2025, 2)->penalty)->toBe('0.00')
        ->and($payment->fresh()->load('allocations')->allocations->sole()->allocatable_id)->toBe($january->id)
        ->and($accounts->chargeBalanceCents($charge->fresh()))->toBe(20000);
});

test('a partly paid landowner month is reduced to the amount already paid and the receipt stays there', function () {
    Setting::current()->update(['penalty_percent' => '3.00']);
    $land = Property::factory()->create(['property_type_id' => $this->houseType->id]);
    $billing = app(BillingService::class);
    $accounts = app(AccountService::class);

    $this->travelTo(Carbon::parse('2025-03-20'));
    $billing->generatePeriod(2025, 1);
    $payment = $billing->recordPayment($land, ['amount' => '200.00', 'paid_on' => '2025-03-20', 'method' => 'Cash']);
    $charge = $billing->createCharge($land, 'Special assessment', '200.00', '2025-02-01');
    $land->update(['property_type_id' => $this->lotType->id]);

    $summary = $billing->rebuildAccounts(CarbonImmutable::parse('2025-01-01'));
    $january = duesStatement($land, 2025, 1);
    $payment->refresh()->load('allocations');

    expect($summary['landowner_months_wiped'])->toBe(1)
        ->and($summary['landowner_dues_removed_cents'])->toBe(30000)
        ->and($january->regular)->toBe('200.00')
        ->and($january->penalty)->toBe('12.00')
        ->and($accounts->statementBalanceCents($january))->toBe(1200)
        ->and($payment->allocations->sole()->allocatable_id)->toBe($january->id)
        ->and($payment->allocations->sole()->amount)->toBe('200.00')
        ->and($accounts->summary($land)['credit_cents'])->toBe(0)
        ->and($accounts->chargeBalanceCents($charge->fresh()))->toBe(20000);

    $this->travelTo(Carbon::parse('2025-08-20'));
    $billing->recalculateAll();

    expect(duesStatement($land, 2025, 1)->regular)->toBe('200.00')
        ->and(duesStatement($land, 2025, 1)->penalty)->toBe('12.00')
        ->and($payment->fresh()->load('allocations')->allocations->sole()->allocatable_id)->toBe($january->id)
        ->and($payment->fresh()->allocations->sole()->amount)->toBe('200.00');
});

test('an owner of a house and a lot keeps monthly dues through a rebuild', function () {
    $user = User::factory()->create();
    $lot = Property::factory()->create(['property_type_id' => $this->lotType->id]);
    $house = Property::factory()->create(['property_type_id' => $this->houseType->id]);
    giveOwner($lot, $user);
    giveOwner($house, $user);

    $billing = app(BillingService::class);
    $billing->generatePeriod(2025, 3);
    $summary = $billing->rebuildAccounts(CarbonImmutable::parse('2025-01-01'), '800.00');

    expect($lot->id)->toBeLessThan($house->id)
        ->and($summary['landowner_months_wiped'])->toBe(0)
        ->and($summary['landowner_dues_removed_cents'])->toBe(0)
        ->and(duesStatement($lot, 2025, 1)->regular)->toBe('800.00')
        ->and(duesStatement($lot, 2025, 3)->regular)->toBe('800.00')
        ->and(duesStatement($house, 2025, 3)->regular)->toBe('0.00');
});

test('a dry run reports wiped landowner dues and saves nothing', function () {
    $land = Property::factory()->create(['property_type_id' => $this->houseType->id]);
    app(BillingService::class)->generatePeriod(2025, 1);
    app(BillingService::class)->generatePeriod(2025, 2);
    $land->update(['property_type_id' => $this->lotType->id]);

    $exit = Artisan::call('billing:rebuild-accounts', ['--from' => '2025-01', '--dry-run' => true]);
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($output)->toContain('Landowner months wiped')
        ->and($output)->toContain('Landowner dues removed')
        ->and($output)->toContain('₱1,000.00')
        ->and($output)->toContain('Dry run: nothing was saved.');

    expect($land->statements()->count())->toBe(2)
        ->and(duesStatement($land, 2025, 1)->regular)->toBe('500.00')
        ->and(duesStatement($land, 2025, 2)->regular)->toBe('500.00');
});
