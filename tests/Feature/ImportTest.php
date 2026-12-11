<?php

namespace Tests\Feature;

use App\Enums\Currency;
use App\Models\Account;
use App\Models\Entry;
use App\Models\Envelope;
use App\Models\FileImport;
use App\Models\Rule;
use App\Models\User;
use App\Support\Balances;
use App\Support\Import\CsvFile;
use App\Support\Import\OfxFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Volt\Volt;
use Tests\TestCase;

/**
 * .specs/finances.md, Done when: a CSV and an OFX file import once, with no
 * duplicates on a second import. Plus what makes that true for real bank
 * files: guessed columns, remembered layouts, a refused currency.
 */
class ImportTest extends TestCase
{
    use RefreshDatabase;

    private const CSV = <<<'CSV'
    Date,Description,Amount
    2026-12-02,KROGER #412 TORONTO,-84.20
    2026-12-03,PAYROLL DEPOSIT,"2,500.00"
    2026-12-03,TIM HORTONS,-3.15
    2026-12-03,TIM HORTONS,-3.15
    CSV;

    private const OFX = <<<'OFX'
    OFXHEADER:100
    DATA:OFXSGML
    VERSION:102

    <OFX>
    <BANKMSGSRSV1><STMTTRNRS><STMTRS>
    <CURDEF>CAD
    <BANKTRANLIST>
    <DTSTART>20261201
    <STMTTRN>
    <TRNTYPE>DEBIT
    <DTPOSTED>20261204120000.000[-5:EST]
    <TRNAMT>-212.15
    <FITID>202612040001
    <NAME>COSTCO WHOLESALE
    </STMTTRN>
    <STMTTRN>
    <TRNTYPE>CREDIT
    <DTPOSTED>20261205
    <TRNAMT>40.00
    <FITID>202612050002
    <NAME>E-TRANSFER &amp; CO
    </STMTTRN>
    </BANKTRANLIST>
    </STMTRS></STMTTRNRS></BANKMSGSRSV1>
    </OFX>
    OFX;

    private function upload(Account $account, string $name, string $content)
    {
        return Volt::actingAs(User::factory()->create())
            ->test('imports.create')
            ->set('account_id', $account->id)
            ->set('upload', UploadedFile::fake()->createWithContent($name, $content));
    }

    public function test_a_csv_imports_once_and_a_second_import_adds_nothing(): void
    {
        $account = Account::factory()->create(['name' => 'TD Chequing']);

        $this->upload($account, 'td.csv', self::CSV)
            ->assertSee('4 new')
            ->call('import')
            ->assertHasNoErrors()
            ->assertSee('Added 4 lines to TD Chequing.');

        $this->assertSame(4, Entry::count());
        $this->assertSame(-8420 + 250000 - 315 - 315, Balances::account($account));
        // Two identical coffees on one day are two lines, not a duplicate.
        $this->assertSame(2, Entry::where('payee', 'TIM HORTONS')->count());

        $this->upload($account, 'td.csv', self::CSV)
            ->assertSee('4 already here')
            ->assertSee('Every line in this file is already here.');

        $this->assertSame(4, Entry::count());
    }

    public function test_a_csv_with_decimal_commas_imports_at_the_right_amount(): void
    {
        $account = Account::factory()->create();
        $csv = "Date;Description;Amount\n2026-12-02;KROGER;-84,20\n2026-12-03;PAYROLL;\"1.234,56\"\n2026-12-04;RENT;\"1,234\"\n";

        $this->upload($account, 'bank.csv', $csv)->call('import')->assertHasNoErrors();

        $this->assertSame(-8420, Entry::where('payee', 'KROGER')->sole()->realAmount());
        $this->assertSame(123456, Entry::where('payee', 'PAYROLL')->sole()->realAmount());
        // A comma before three digits still separates thousands.
        $this->assertSame(123400, Entry::where('payee', 'RENT')->sole()->realAmount());
    }

    public function test_an_overlapping_csv_adds_only_the_new_lines(): void
    {
        $account = Account::factory()->create();
        $this->upload($account, 'a.csv', self::CSV)->call('import');

        $later = self::CSV."\n2026-12-04,SHOPPERS DRUG MART,-12.99";
        $this->upload($account, 'b.csv', $later)->assertSee('1 new')->call('import')->assertHasNoErrors();

        $this->assertSame(5, Entry::count());
        $this->assertSame(1, FileImport::latest('id')->first()->added);
        $this->assertSame(4, FileImport::latest('id')->first()->skipped);
    }

    public function test_an_ofx_imports_once_by_the_banks_own_ids(): void
    {
        $account = Account::factory()->create(['name' => 'TD Chequing']);

        $this->upload($account, 'td.ofx', self::OFX)->call('import')->assertHasNoErrors();

        $this->assertSame(2, Entry::count());
        $this->assertSame(-21215 + 4000, Balances::account($account));
        $costco = Entry::where('payee', 'COSTCO WHOLESALE')->sole();
        $this->assertSame('2026-12-04', $costco->date->toDateString());
        $this->assertSame('E-TRANSFER & CO', Entry::where('external_id', $account->id.':id:202612050002')->sole()->payee);

        $this->upload($account, 'td.ofx', self::OFX)->assertSee('Every line in this file is already here.');
        $this->assertSame(2, Entry::count());
    }

    public function test_an_ofx_in_another_currency_is_refused_with_what_to_do(): void
    {
        $account = Account::factory()->usd()->create(['name' => 'Chase Checking']);

        $this->upload($account, 'td.ofx', self::OFX)
            ->assertSee('This file is in CAD, and Chase Checking is kept in USD.')
            ->call('import')
            ->assertHasErrors('upload');

        $this->assertSame(0, Entry::count());
    }

    public function test_rules_place_on_import_and_the_rest_waits_for_review(): void
    {
        $month = Envelope::factory()->create(['name' => 'Month Money']);
        $account = Account::factory()->create(['usual_envelope_id' => $month->id]);
        Rule::factory()->create(['match' => 'kroger', 'envelope_id' => $month->id, 'payee' => 'Kroger']);

        $this->upload($account, 'td.csv', self::CSV)
            ->assertSee('rules place 1')
            ->call('import')
            ->assertSee('Rules placed 1.')
            ->assertSee('3 wait in');

        $kroger = Entry::where('payee', 'Kroger')->sole();
        $this->assertSame(0, $kroger->toPlace());
        $this->assertSame(3, Entry::query()->waiting()->count());
        // The usual envelope is only a suggestion; nothing else was placed.
        $this->assertSame(-8420, Balances::envelope($month->id, Currency::CAD));
    }

    public function test_a_headerless_csv_with_withdrawals_and_deposits_is_read(): void
    {
        // TD Canada Trust's export: date, description, withdrawal, deposit, balance.
        $csv = CsvFile::parse("12/02/2026,KROGER,84.20,,1915.80\n12/03/2026,PAYROLL,,2500.00,4415.80\n");
        $layout = $csv->guess();

        $this->assertFalse($layout['header']);
        $this->assertSame('m/d/Y', $layout['date_format']);
        $this->assertSame([0, 1, 2, 3], [$layout['date'], $layout['payee'], $layout['debit'], $layout['credit']]);

        $lines = $csv->read($layout)['lines'];
        $this->assertSame([-8420, 250000], array_map(fn ($l) => $l->amount, $lines));
        $this->assertSame('2026-12-03', $lines[1]->date->toDateString());
    }

    public function test_the_layout_is_remembered_on_the_account(): void
    {
        $account = Account::factory()->create();
        $card = "Posted Date,Payee,Amount\n12/02/2026,AMAZON,46.18\n";

        $this->upload($account, 'card.csv', $card)
            ->set('layout.flip', true)
            ->call('import')
            ->assertHasNoErrors();

        $this->assertSame(-4618, Balances::account($account));
        $this->assertTrue($account->fresh()->csv_layout['flip']);

        $this->upload($account, 'card2.csv', "Posted Date,Payee,Amount\n12/05/2026,TARGET,110.00\n")
            ->assertSet('layout.flip', true);
    }

    public function test_an_import_can_be_taken_back_whole(): void
    {
        $account = Account::factory()->create();
        $this->upload($account, 'td.csv', self::CSV)->call('import');

        Volt::actingAs(User::factory()->create())
            ->test('imports.create')
            ->call('takeBack', FileImport::sole()->id);

        $this->assertSame(0, Entry::count());
        $this->assertSame(0, FileImport::count());
    }

    public function test_a_file_that_is_neither_is_refused_with_what_to_do(): void
    {
        $account = Account::factory()->create();

        $this->upload($account, 'statement.pdf', '%PDF-1.4')
            ->assertHasErrors(['upload' => 'extensions']);
    }

    public function test_ofx_reads_version_two_xml_too(): void
    {
        $xml = '<?xml version="1.0"?><?OFX OFXHEADER="200"?><OFX><CURDEF>USD</CURDEF><BANKTRANLIST>'
            .'<STMTTRN><DTPOSTED>20261207</DTPOSTED><TRNAMT>-46.18</TRNAMT><FITID>A1</FITID><NAME>AMAZON</NAME></STMTTRN>'
            .'</BANKTRANLIST></OFX>';

        $read = OfxFile::read($xml);
        $this->assertSame('USD', $read['currency']);
        $this->assertSame(-4618, $read['lines'][0]->amount);
        $this->assertSame('AMAZON', $read['lines'][0]->payee);
        $this->assertSame('A1', $read['lines'][0]->bankId);
    }
}
