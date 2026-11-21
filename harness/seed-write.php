<?php

/**
 * Exercise: leave a small, fixed set of ordinary-looking records in the disposable file - a
 * supplier and three purchases (paid, part-paid, unpaid in PHP), a customer and a paid sale, an
 * item, three manual journals - for read-only consumers to test against. WRITES, and deliberately
 * leaves them. Refuses any file but SAASU_DISPOSABLE_FILE_ID. Sends no email. A first run spends
 * about 35 requests; a later one finds the records, creates nothing and prints their ids.
 *
 * Read-only by default. Needs SAASU_WRITE=1, and in an agent session SAASU_AGENT_MAY_WRITE=1 on
 * the command line. The file needs multi-currency on for the PHP purchase.
 *
 * Unlike every other writing exercise, nothing here is named `ZZ`, so the sweep never removes it:
 * the records are the point. Every one is named `Seed`. The supplier's contact reference
 * SEED-SUPPLIER is how a later run knows the ledger is already seeded, and a journal summarised
 * `Seed journal` dated this month how it knows the journals are. Each half is seeded on its own,
 * so the journals, added later, reach a file whose ledger was seeded before them.
 *
 * The journals: a USD conversion between a USD bank account and the AUD one at a fixed rate, as a
 * PayPal currency conversion is entered; an AUD one touching neither bank, with a contact and a
 * tag; and an AUD transfer from the bank to supplies.
 *
 * @var Hampel\Rig\Io $io
 */

use Hampel\Saasu\Api\Enum\AccountType;
use Hampel\Saasu\Api\Enum\InvoiceLayout;
use Hampel\Saasu\Api\Enum\InvoiceType;
use Hampel\Saasu\Api\Exception\ExceptionInterface;
use Hampel\Saasu\Api\Filter\DateRange;
use Hampel\Saasu\Api\Filter\InvoiceFilter;
use Hampel\Saasu\Api\Filter\JournalFilter;
use Hampel\Saasu\Api\Request\AccountRequest;
use Hampel\Saasu\Api\Request\ContactRequest;
use Hampel\Saasu\Api\Request\InvoiceLineItemRequest;
use Hampel\Saasu\Api\Request\InvoiceRequest;
use Hampel\Saasu\Api\Request\ItemRequest;
use Hampel\Saasu\Api\Request\JournalItemRequest;
use Hampel\Saasu\Api\Request\JournalRequest;
use Hampel\Saasu\Api\Request\PaymentItemRequest;
use Hampel\Saasu\Api\Request\PaymentRequest;

require __DIR__ . '/lib/harness.php';
require __DIR__ . '/lib/sweep.php';

$io->title('saasu · seed write');

$fileId = harness_require_disposable_file($io);

$live = harness_mode($io, 'SAASU_WRITE', 'SAASU_AGENT_MAY_WRITE', sprintf(
    'file %s will get a supplier, a customer, accounts, an item, three purchases, a sale, three payments and three journals, and KEEP them',
    $fileId
));

$saasu = harness_client($io, 60);

if (!$live) {
    harness_spent($io, $saasu);

    exit(0);
}

$failures = 0;
$month = (new DateTimeImmutable('now', new DateTimeZone('Australia/Sydney')))->modify('first day of this month');
$day = static fn (int $n): string => $month->modify('+' . ($n - 1) . ' days')->format('Y-m-d');

$describe = static function (int $id) use ($saasu): string {
    $invoice = $saasu->invoices()->get($id);

    return sprintf(
        '#%d, %s, %s %s, dated %s, number %s, PO %s, owed %s, %s',
        $id,
        $invoice->transactionType ?? '?',
        $invoice->currency ?? '?',
        var_export($invoice->totalAmount, true),
        $invoice->transactionDate?->format('Y-m-d') ?? '?',
        $invoice->invoiceNumber ?? '-',
        $invoice->purchaseOrderNumber ?? '-',
        var_export($invoice->amountOwed, true),
        $invoice->paymentStatus ?? '?'
    );
};

try {
    $existing = $saasu->contacts()->firstWithReference('SEED-SUPPLIER');

    if ($existing !== null) {
        $io->info('ledger already seeded - creating none of it');
        $customer = $saasu->contacts()->firstWithReference('SEED-CUSTOMER');
        $io->values([
            'supplier contact' => '#' . $existing->id,
            'customer contact' => $customer === null ? 'MISSING' : '#' . $customer->id,
        ]);

        $range = DateRange::between('2000-01-01', '2099-12-31');

        foreach ([$existing, $customer] as $contact) {
            if ($contact === null) {
                continue;
            }

            foreach ($saasu->invoices()->all(InvoiceFilter::all()->billedTo((int) $contact->id)->datedBetween($range)) as $invoice) {
                $io->values(['invoice' => $describe((int) $invoice->id)]);
            }
        }
    } else {
        $io->info('seeding');

        $base = $saasu->files()->identity()->currencyCode ?? 'AUD';
        $codes = [];

        foreach ($saasu->taxCodes()->all() as $code) {
            $codes[$code->code] = (int) $code->id;
        }

        foreach (['G1', 'G11', 'G11,G14'] as $needed) {
            if (!isset($codes[$needed])) {
                throw new RuntimeException("the file has no {$needed} tax code; it has " . implode(', ', array_keys($codes)));
            }
        }

        $supplies = (int) $saasu->accounts()->create(AccountRequest::of('Seed Office Supplies', AccountType::Expense, $base))->id;
        $software = (int) $saasu->accounts()->create(AccountRequest::of('Seed Software Subscriptions', AccountType::Expense, $base))->id;
        $sales = (int) $saasu->accounts()->create(AccountRequest::of('Seed Sales', AccountType::Income, $base))->id;
        $bank = (int) $saasu->accounts()->create(
            AccountRequest::of('Seed Business Cheque', AccountType::Asset, $base)
                ->withBankAccount(true)->withBankAccountName('Seed Business Cheque')->withBsb('062000')->withAccountNumber('12345678')
        )->id;

        $supplier = (int) $saasu->contacts()->create(
            ContactRequest::person('Seed', 'Supplier')->withSupplier(true)
                ->withEmailAddress('accounts@seed-supplier.example.com')->withContactReference('SEED-SUPPLIER')
        )->id;
        $customer = (int) $saasu->contacts()->create(
            ContactRequest::person('Seed', 'Customer')->asCustomer()
                ->withEmailAddress('billing@seed-customer.example.com')->withContactReference('SEED-CUSTOMER')
        )->id;

        $item = (int) $saasu->items()->create(
            ItemRequest::inventory('SEED-WIDGET', 'Seed widget')->withInventoried(false)
                ->sold($sales, 55.00, $codes['G1'])->bought($supplies, 22.00, $codes['G11'])
        )->id;

        // Entered as a person enters a supplier's bill: their number, our PO, two lines on two
        // accounts under two tax codes.
        $purchase = static fn (string $date, string $number, string $po, float $first, float $second): InvoiceRequest => InvoiceRequest::purchase(InvoiceType::TaxInvoice, InvoiceLayout::Service, $date)
            ->withDueDate($date)
            ->withBillingContactId($supplier)
            ->withInvoiceNumber($number)
            ->withPurchaseOrderNumber($po)
            ->withTaxInclusive(true)
            ->withSummary("Seed purchase {$number}")
            ->addLineItem(InvoiceLineItemRequest::service('Printer paper and toner', $supplies, $first, 'G11'))
            ->addLineItem(InvoiceLineItemRequest::service('Software subscription', $software, $second, 'G11,G14'));

        $paid = (int) $saasu->invoices()->create($purchase($day(3), 'SUP-1001', 'PO-SEED-1', 165.00, 40.00))->id;
        $partPaid = (int) $saasu->invoices()->create($purchase($day(10), 'SUP-1002', 'PO-SEED-2', 330.00, 70.00))->id;
        $php = (int) $saasu->invoices()->create($purchase($day(17), 'SUP-1003', 'PO-SEED-3', 5500.00, 1200.00)->inCurrency('PHP'))->id;

        $sale = (int) $saasu->invoices()->create(
            InvoiceRequest::sale(InvoiceType::TaxInvoice, InvoiceLayout::Item, $day(12))
                ->withDueDate($day(12))
                ->withBillingContactId($customer)
                ->withAutoNumber()
                ->withPurchaseOrderNumber('CUST-PO-77')
                ->withTaxInclusive(true)
                ->withSummary('Seed sale')
                ->addLineItem(InvoiceLineItemRequest::item($item, 2, 55.00, 'G1', 'Seed widget'))
        )->id;

        $paidPayment = (int) $saasu->payments()->create(
            PaymentRequest::paid($day(5), $bank, [PaymentItemRequest::of($paid, 205.00)])->withReference('EFT-SEED-1')->withSummary('Seed payment SUP-1001')
        )->id;
        $partPayment = (int) $saasu->payments()->create(
            PaymentRequest::paid($day(14), $bank, [PaymentItemRequest::of($partPaid, 150.00)])->withReference('EFT-SEED-2')->withSummary('Seed part payment SUP-1002')
        )->id;
        $salePayment = (int) $saasu->payments()->create(
            PaymentRequest::received($day(15), $bank, [PaymentItemRequest::of($sale, 110.00)])->withReference('DEP-SEED-1')->withSummary('Seed receipt')
        )->id;

        $io->line();
        $io->info('seeded');
        $io->values([
            'supplier contact' => "#{$supplier}, reference SEED-SUPPLIER",
            'customer contact' => "#{$customer}, reference SEED-CUSTOMER",
            'bank account' => "#{$bank}, Seed Business Cheque",
            'other accounts' => "supplies #{$supplies}, software #{$software}, sales #{$sales}",
            'item' => "#{$item}, SEED-WIDGET",
            'purchase, paid' => $describe($paid),
            'purchase, part-paid' => $describe($partPaid),
            'purchase, PHP' => $describe($php),
            'sale' => $describe($sale),
            'payments' => sprintf('#%d on SUP-1001 (%s), #%d on SUP-1002 (%s), #%d on the sale (%s)', $paidPayment, $day(5), $partPayment, $day(14), $salePayment, $day(15)),
        ]);
    }

    $io->line();
    $io->info('journals');

    $thisMonth = DateRange::between($day(1), $month->modify('last day of this month')->format('Y-m-d'));
    $seeded = array_values(array_filter(
        $saasu->journals()->all(JournalFilter::all()->datedBetween($thisMonth)),
        static fn ($journal): bool => str_starts_with((string) $journal->summary, 'Seed journal')
    ));

    $named = [];

    foreach ($saasu->accounts()->all() as $account) {
        $named[(string) $account->name] = $account;
    }

    $describeJournal = static function (int $id) use ($saasu): string {
        $journal = $saasu->journals()->get($id);
        $lines = array_map(static fn ($line): string => sprintf('%s #%d %s', $line->type, $line->accountId, var_export($line->amount, true)), $journal->items);

        return sprintf(
            '#%d, %s, %s rate %s auto %s, contact %s, tags [%s], ref %s: %s',
            $id,
            $journal->transactionDate?->format('Y-m-d') ?? '?',
            $journal->currency ?? '?',
            var_export($journal->fxRate, true),
            var_export($journal->autoPopulateFxRate, true),
            $journal->journalContactId === null ? '-' : '#' . $journal->journalContactId,
            implode(', ', $journal->tags),
            $journal->reference ?? '-',
            implode('; ', $lines)
        );
    };

    if ($seeded !== []) {
        $io->line('  already seeded - creating nothing');

        foreach ($seeded as $journal) {
            $io->values(['journal' => $describeJournal((int) $journal->id)]);
        }

        // What Saasu itself writes for a whole amount, before json_decode() can tidy it: a decoder
        // re-encoding in PHP prints 200.0 as 200, so only the raw body can say.
        $body = (string) harness_raw($saasu, 'GET', 'Journal/' . $seeded[0]->id)->getBody();
        preg_match_all('/"(Amount|FxRate)":\s*([-0-9.eE]+)/', $body, $wire, PREG_SET_ORDER);
        $io->values(['raw amounts' => implode(', ', array_map(static fn (array $m): string => "{$m[1]} {$m[2]}", $wire))]);
    } else {
        foreach (['Seed Business Cheque', 'Seed Office Supplies', 'Seed Software Subscriptions'] as $needed) {
            if (!isset($named[$needed])) {
                throw new RuntimeException("no {$needed} account - seed the ledger first");
            }
        }

        $base = $saasu->files()->identity()->currencyCode ?? 'AUD';
        $aud = (int) $named['Seed Business Cheque']->id;
        $supplies = (int) $named['Seed Office Supplies']->id;
        $software = (int) $named['Seed Software Subscriptions']->id;

        $usd = isset($named['Seed PayPal USD'])
            ? (int) $named['Seed PayPal USD']->id
            : (int) $saasu->accounts()->create(
                AccountRequest::of('Seed PayPal USD', AccountType::Asset, 'USD')
                    ->withBankAccount(true)->withBankAccountName('Seed PayPal USD')->withBsb('062000')->withAccountNumber('87654321')
            )->id;

        $customerContact = $saasu->contacts()->firstWithReference('SEED-CUSTOMER');

        if ($customerContact === null) {
            throw new RuntimeException('no SEED-CUSTOMER contact - seed the ledger first');
        }

        // USD 200.00 out of PayPal into the AUD bank at a fixed 1.5: the journal is in USD, so the
        // AUD bank's line is the USD amount too, and Saasu books it at the rate.
        $conversion = (int) $saasu->journals()->create(
            JournalRequest::of($day(18), [
                JournalItemRequest::debit($aud, 200.00),
                JournalItemRequest::credit($usd, 200.00),
            ])->withSummary('Seed journal: PayPal USD conversion')->withReference('CONV-SEED-1')
                ->withCurrency('USD')->withFxRate(1.5)->withAutoPopulateFxRate(false)
        )->id;

        $reclass = (int) $saasu->journals()->create(
            JournalRequest::of($day(19), [
                JournalItemRequest::debit($software, 40.00),
                JournalItemRequest::credit($supplies, 40.00),
            ])->withSummary('Seed journal: reclassify software')->withReference('RECL-SEED-1')
                ->withCurrency($base)->withJournalContactId((int) $customerContact->id)->withTags(['seed-tag'])
        )->id;

        $transfer = (int) $saasu->journals()->create(
            JournalRequest::of($day(20), [
                JournalItemRequest::debit($supplies, 25.00),
                JournalItemRequest::credit($aud, 25.00),
            ])->withSummary('Seed journal: petty cash supplies')->withReference('PETTY-SEED-1')->withCurrency($base)
        )->id;

        $io->values([
            'USD bank account' => "#{$usd}, Seed PayPal USD",
            'AUD bank account' => "#{$aud}, Seed Business Cheque",
            'conversion' => $describeJournal($conversion),
            'reclassification' => $describeJournal($reclass),
            'transfer' => $describeJournal($transfer),
        ]);
    }
} catch (ExceptionInterface|RuntimeException $e) {
    $failures++;
    $io->error($e::class . ': ' . $e->getMessage());

    if ($e instanceof Hampel\Saasu\Api\Exception\ApiException && $e->body !== '') {
        $io->line('  raw body: ' . substr(str_replace(["\r", "\n"], ' ', $e->body), 0, 400));
    }

    $io->line('  Anything created before the failure is named Seed and is NOT swept - remove it by hand before rerunning.');
} finally {
    harness_spent($io, $saasu);
}

if ($failures > 0) {
    exit(1);
}
