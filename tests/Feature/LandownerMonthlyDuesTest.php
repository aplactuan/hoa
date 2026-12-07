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

test('monthly dues already recorded for a landowner are kept when later months are billed and accounts are rebuilt', function () {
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
    $billing->rebuildAccounts(CarbonImmutable::parse('2025-01-01'), '800.00');

    expect(duesStatement($land, 2025, 1)->id)->toBe($january->id)
        ->and(duesStatement($land, 2025, 1)->regular)->toBe('500.00')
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
