<?php

namespace Database\Seeders;

use App\Enums\AccountKind;
use App\Enums\CategoryKind;
use App\Enums\Currency;
use App\Enums\EntityKind;
use App\Enums\LoanDirection;
use App\Enums\Standing;
use App\Models\Account;
use App\Models\Category;
use App\Models\Commitment;
use App\Models\Entity;
use App\Models\Envelope;
use App\Models\Investment;
use App\Models\InvestmentGroup;
use App\Models\Loan;
use App\Models\Rule;
use App\Models\Tag;
use App\Models\User;
use App\Support\Balances;
use App\Support\Ledger;
use App\Support\Rate;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

class DatabaseSeeder extends Seeder
{
    /**
     * One account you can sign in with, and money shaped like Jacob's: the
     * envelopes and accounts of the design mockup, sample figures, CAD
     * balanced and USD with a few purchases still to place. Development
     * only; never run this against production.
     */
    public function run(): void
    {
        User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'is_admin' => true,
        ]);

        $start = Carbon::parse('2026-12-01');

        $personal = Entity::create(['name' => 'Personal', 'kind' => EntityKind::Personal]);
        $business = Entity::create(['name' => 'Business', 'kind' => EntityKind::Business]);
        $charity = Entity::create(['name' => 'Charity', 'kind' => EntityKind::Charity]);

        $envelopes = collect([
            'Month Money' => [4_812_40 + 84_20 + 212_15, 1_206_75],
            'Long Term Savings' => [38_450_00, 12_300_00],
            "Ma'aser" => [2_184_60, 640_00],
            'Nonna Money' => [6_200_00, 21_480_55],
            'Set Aside: Car' => [3_500_00, null],
            'Presents' => [-120_35, null],
            'Business Operating' => [18_930_12, null],
            'Charity Funds' => [7_640_00, null],
        ])->map(function (array $cash, string $name) use ($start) {
            $envelope = Envelope::create(['name' => $name, 'standing' => Standing::Confirmed, 'is_maaser' => $name === "Ma'aser"]);
            Ledger::setOpening($envelope, Currency::CAD, $cash[0] ?? 0, $start);
            Ledger::setOpening($envelope, Currency::USD, $cash[1] ?? 0, $start);

            return $envelope;
        });

        $account = function (Entity $entity, string $name, AccountKind $kind, Currency $currency, int $opening, ?string $usual = null) use ($start, $envelopes) {
            $account = Account::create([
                'entity_id' => $entity->id,
                'name' => $name,
                'kind' => $kind,
                'currency' => $currency,
                'usual_envelope_id' => $usual ? $envelopes[$usual]->id : null,
                'standing' => Standing::Confirmed,
            ]);
            Ledger::setOpening($account, $currency, $opening, $start);

            return $account;
        };

        $chequing = $account($personal, 'TD Chequing', AccountKind::Bank, Currency::CAD, 9_184_22 + 84_20 + 212_15, 'Month Money');
        $account($personal, 'TD Savings', AccountKind::Bank, Currency::CAD, 46_580_03 - 120_35);
        $account($personal, 'Cash', AccountKind::Cash, Currency::CAD, 512_40);
        $account($personal, 'TD US Account', AccountKind::Bank, Currency::USD, 11_945_82);
        $chase = $account($personal, 'Chase Checking', AccountKind::Bank, Currency::USD, 6_412_88 + 1_156_18, 'Month Money');
        $account($personal, 'Chase Savings', AccountKind::Bank, Currency::USD, 22_000_00 - 1_156_18);
        $account($personal, 'Cash', AccountKind::Cash, Currency::USD, 340_00);
        $account($business, 'TD Business', AccountKind::Bank, Currency::CAD, 18_930_12, 'Business Operating');
        $account($charity, 'Charity Account', AccountKind::Bank, Currency::CAD, 7_640_00, 'Charity Funds');

        $food = Category::create(['name' => 'Food', 'kind' => CategoryKind::Expense]);
        $groceries = Category::create(['name' => 'Groceries', 'kind' => CategoryKind::Expense, 'parent_id' => $food->id]);
        Category::create(['name' => 'Household', 'kind' => CategoryKind::Expense]);
        $salary = Category::create(['name' => 'Salary', 'kind' => CategoryKind::Income]);
        $gains = Category::create(['name' => 'Investment gains', 'kind' => CategoryKind::Income, 'maaser_rate' => 2000]);
        $pesach = Tag::create(['name' => 'Pesach']);
        Tag::create(['name' => 'Simcha']);

        $month = $envelopes['Month Money']->id;
        Ledger::recordTransaction($chequing, $start->copy()->addDays(3), 'Kroger', -84_20, [
            ['envelope_id' => $month, 'amount' => -84_20, 'category_id' => $groceries->id, 'tags' => [$pesach->id]],
        ]);
        Ledger::recordTransaction($chequing, $start->copy()->addDays(5), 'Costco', -212_15, [
            ['envelope_id' => $month, 'amount' => -160_00, 'category_id' => $groceries->id, 'description' => 'Food'],
            ['envelope_id' => $envelopes['Presents']->id, 'amount' => -52_15, 'description' => 'Gift for the Levys'],
        ]);
        Rule::create(['match' => 'KROGER', 'envelope_id' => $month, 'category_id' => $groceries->id, 'payee' => 'Kroger', 'direction' => 'out']);

        // Income with its ma'aser: the salary's set aside in full, the gain
        // not yet, so the Ma'aser page has something still to take.
        $pay = Ledger::recordTransaction($chequing, $start->copy()->addDays(4), 'Retalon', 3_200_00, [
            ['envelope_id' => $month, 'amount' => 3_200_00, 'category_id' => $salary->id],
        ]);
        Ledger::setAsideMaaser($pay, $envelopes['Month Money'], $envelopes["Ma'aser"], 320_00, $pay->date);
        Ledger::recordTransaction($chase, $start->copy()->addDays(6), 'Debenture profit', 850_00, [
            ['envelope_id' => $envelopes['Nonna Money']->id, 'amount' => 850_00, 'category_id' => $gains->id],
        ]);

        Ledger::recordTransaction($chase, $start->copy()->addDays(7), 'Amazon', -46_18);
        Ledger::recordTransaction($chase, $start->copy()->addDays(8), 'Target', -110_00);

        // Long Term Savings takes up the slack, so CAD comes out balanced and
        // USD short by exactly the two purchases still to place.
        $savings = $envelopes['Long Term Savings'];
        foreach (Balances::check() as $code => $check) {
            $unplaced = $code === 'USD' ? -156_18 : 0;
            $opening = Ledger::opening($savings, Currency::from($code))->postings->first()->amount;
            Ledger::setOpening($savings, Currency::from($code), $opening + $check['toPlace'] - $unplaced, $start);
        }

        // A move and an exchange touch envelopes only, so the balance check
        // above stays as it is.
        Ledger::recordMove($envelopes['Long Term Savings'], $envelopes['Set Aside: Car'], Currency::CAD, 500_00, $start->copy()->addDays(6), 'Winter tires');
        Ledger::exchange($envelopes['Nonna Money'], Currency::USD, 1_000_00, Rate::parse('1.3725'), $savings, $start->copy()->addDays(9));

        // Investments and loans, from openings and a valuation: Assets and
        // Loans, which the balance check leaves alone.
        $properties = InvestmentGroup::create(['name' => 'Properties']);
        $pine = Investment::create(['name' => 'Pine Street', 'envelope_id' => $envelopes['Nonna Money']->id, 'currency' => Currency::USD]);
        $pine->groups()->attach($properties);
        Ledger::setHoldingOpening($pine, 400_000_00, Carbon::parse('2024-06-01'));
        Ledger::value($pine, Carbon::parse('2026-11-15'), 412_000_00, null, 'Broker estimate');
        $mortgage = Loan::create(['name' => 'Mortgage on Pine Street', 'direction' => LoanDirection::Taken, 'currency' => Currency::USD, 'envelope_id' => $envelopes['Nonna Money']->id, 'investment_id' => $pine->id]);
        Ledger::setHoldingOpening($mortgage, 186_400_00, $start);

        $condo = Investment::create(['name' => 'Harbour Condo', 'envelope_id' => $savings->id, 'currency' => Currency::CAD, 'standing' => Standing::Provisional]);
        $condo->groups()->attach($properties);
        Ledger::setHoldingOpening($condo, 50_000_00, Carbon::parse('2025-09-01'));
        Commitment::create(['investment_id' => $condo->id, 'amount' => 25_000_00, 'due_on' => '2027-03-01', 'description' => 'Second deposit']);

        $moshe = Loan::create(['name' => 'Moshe', 'direction' => LoanDirection::Given, 'currency' => Currency::CAD, 'envelope_id' => $savings->id]);
        Ledger::setHoldingOpening($moshe, 15_000_00, $start);
    }
}
