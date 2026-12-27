<?php

declare(strict_types=1);

/**
 * OrderPays for FOSSBilling.
 *
 * Clients pay their invoices with crypto without leaving this FOSSBilling: the payment is drawn in its own page.
 * When the payment is confirmed, OrderPays tells this FOSSBilling and the invoice is marked paid.
 *
 * What is recorded always comes from asking OrderPays: a notification only says "look again".
 */

// In a folder of its own: FOSSBilling takes every PHP file that lies beside this one for one more payment gateway.
require_once __DIR__ . '/lib/OrderPaysClient.php';

class Payment_Adapter_Orderpays implements FOSSBilling\InjectionAwareInterface
{
    /** Filled in when the plugin is downloaded from OrderPays. */
    private const URL = 'https://orderpays.com';
    /** The invoice's number at OrderPays is this, its id and a mark: "FOSSBILLING-1042-3fa9c1e2b7". */
    private const PREFIX = 'FOSSBILLING-';
    /** How a payment is named on the client's balance. */
    private const WHAT = 'OrderPays transaction ';
    /** Seconds to wait before each new try, when nobody else will try again. */
    private const WAITS = [5, 20, 60];

    protected ?Pimple\Container $di = null;

    public function __construct(private $config)
    {
        // Saving the settings builds the adapter without the addresses of an invoice. Only then is a wrong key refused, and the
        // owner reads why: refusing it on the invoice page would take every other payment method down with this one.
        if (!isset($this->config['notify_url']) && !OrderPaysClient::keyLooksRight($this->config['api_key'] ?? '')) {
            throw new Payment_Exception('The ":pay_gateway" payment gateway is not fully configured. Please configure the :missing', [':pay_gateway' => 'OrderPays', ':missing' => 'API key'], 4001);
        }
    }

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public static function getConfig(): array
    {
        return [
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'description' => self::notes(),
            'logo' => [
                'logo' => 'Orderpays/logo.png',
                'height' => '40px',
                'width' => '125px',
            ],
            'form' => [
                // The key is all there is to set up: this FOSSBilling gives its own address to OrderPays with each invoice.
                'api_key' => ['password', ['label' => 'API key', 'secret' => true]],
                // Asked this way round: a FOSSBilling that was set up before this setting existed has no answer, and no answer means "here".
                'outside' => ['select', [
                    'label' => 'Where the client pays',
                    'description' => 'On this site the payment is drawn in its own page: the wallet address, the amount and the time left, and the client never leaves you.',
                    'multiOptions' => ['0' => 'On this site', '1' => 'On the OrderPays payment page'],
                ]],
            ],
        ];
    }

    /** What the owner reads above the settings. FOSSBilling prints it as HTML. */
    private static function notes(): string
    {
        $site = self::e(self::URL);
        $home = defined('SYSTEM_URL') ? (string) SYSTEM_URL : '';
        $html = '<a href="' . $site . '/" target="_blank" rel="noopener"><img src="' . self::e($home) . 'library/Payment/Adapter/Orderpays/logo.png" alt="OrderPays" width="200" height="64"></a><br>'
            . 'Get paid in crypto. Paste the key from the <a href="' . $site . '/api" target="_blank" rel="noopener">API page</a> of your OrderPays account: it starts with op_live_, and there is nothing else to set up. The same key may be used on several sites.<br>'
            . 'Invoices in USD, EUR and GBP are accepted as they are. Another currency is converted with the exchange rates of this FOSSBilling, if USD, EUR or GBP is one of its currencies; if none is, choose only currencies that can be paid under "Accepted currencies".';
        if (!OrderPaysClient::safeUrl($home, true)) {
            $html .= '<br><strong>This FOSSBilling is not on https: clients can pay, but an invoice is marked paid by itself only when its address starts with https://</strong>';
        }

        return $html;
    }

    // ------------------------------------------------------------------ paying

    /** Shown when the client has chosen OrderPays for an invoice. Everything about the payment comes from the invoice itself. */
    public function getHtml($api_admin, $invoice_id, $subscription): string
    {
        $invoice = $this->di['db']->getExistingModelById('Invoice', $invoice_id, 'Invoice not found');
        if ($invoice->status !== Model_Invoice::STATUS_UNPAID) {
            return $this->sentence('This invoice does not need a payment.');
        }
        $ask = $this->ask($invoice);
        if ($ask === null) {
            return $this->sentence('Crypto payment is available for invoices in USD, EUR and GBP.');
        }
        if (OrderPaysClient::amount($ask['amount']) === null) {
            return $this->sentence('Crypto payment is available for amounts from 1.00 to 100,000.00.');
        }

        // The ending comes from the invoice's own random address, so that two FOSSBillings with the same key do not give out the same number.
        $order = self::PREFIX . $invoice->id . '-' . OrderPaysClient::mark((string) $invoice->hash, 10);
        $client = $this->client();
        $before = $this->ready($client) ? $this->pagesBefore($client, $invoice) : null;
        $page = $before === null ? ['url' => '', 'error' => $client->why] : $client->start([
            'order' => $order,
            'amount' => $ask['amount'],
            'currency' => $ask['currency'],
            'description' => trim($invoice->seller_company . ' - Invoice #' . ($invoice->nr ? $invoice->serie . $invoice->nr : $invoice->id), ' -'),
            'locale' => $this->locale(),
            'success' => self::withoutSession($this->config['thankyou_url'] ?? ''),
            'cancel' => self::withoutSession($this->config['cancel_url'] ?? ''),
            'notify' => $client->notifyUrl($this->config['notify_url'] ?? '', $order),
            // Only a page this FOSSBilling made for this very invoice is used again. A client who has one open from before the update goes on with it.
            'own' => [...$before, ...$this->pagesOf($invoice)],
            'known' => fn (string $id): bool => $this->credited($invoice, $id) !== 0,
        ]);
        // A new page is written down before the client sees it. One that was there already (200) keeps what was written when it was made, or is
        // written down when its payment is told: see isOwn().
        if ($page['url'] === '' || ($page['status'] !== 200 && !$this->remember($invoice, $page['id'], $ask))) {
            $this->di['logger']->setChannel('billing')->err('OrderPays could not start the payment of invoice %s: %s', $invoice->id, $page['error'] ?: 'its payment page could not be written down');

            return $this->sentence('Crypto payment is not available right now. Please try again in a few minutes or choose another payment method.');
        }

        $leave = static fn (int $wait): string => '<script>setTimeout(function () { if (!window.OrderPays) window.location.replace(' . json_encode($page['url'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) . '); }, ' . $wait . ');</script>';
        $auto = !empty($this->config['auto_redirect']);
        // The owner wants the payment on the page of OrderPays: only the way there, taken at once where FOSSBilling asks for that.
        if (!empty($this->config['outside'])) {
            return '<p>' . self::e($this->say($auto ? 'You are being taken to the payment page.' : 'You pay on the secure payment page of OrderPays and come back here afterwards.')) . '</p>'
                . '<a class="btn btn-primary" href="' . self::e($page['url']) . '">' . self::e($this->say('Continue to payment')) . '</a>'
                . ($auto ? $leave(0) : '');
        }

        // What stands inside is for a browser that our script does not reach: the way to the payment page, taken by itself after a while.
        $html = '<div' . $client->drawnIn($page) . '><p>' . self::e($this->say('You are being taken to the payment page.')) . '</p>'
            . '<a class="btn btn-primary" href="' . self::e($page['url']) . '">' . self::e($this->say('Continue to payment')) . '</a></div>'
            . $client->boxTag();
        return $html . ($auto ? $leave(6000) : '');
    }

    /** What OrderPays is asked for: the total of the invoice, or its worth in USD, EUR or GBP by the exchange rates of this FOSSBilling. */
    private function ask(Model_Invoice $invoice): ?array
    {
        $total = $this->total($invoice);
        $currency = self::currency($invoice);
        $ask = ['amount' => $total, 'currency' => $currency, 'invoice_total' => $total, 'invoice_currency' => $currency];
        if (in_array($currency, OrderPaysClient::currencies(), true)) {
            return $ask;
        }
        $rates = [];
        foreach ($this->di['db']->getAll('SELECT code, conversion_rate, is_default FROM currency') as $row) {
            // A rate says how much of the currency one unit of the default currency is.
            $rates[strtoupper((string) $row['code'])] = $row['is_default'] ? 1.0 : (float) $row['conversion_rate'];
        }
        foreach (OrderPaysClient::currencies() as $to) {
            if (($rates[$currency] ?? 0) > 0 && ($rates[$to] ?? 0) > 0) {
                return ['amount' => round($total / $rates[$currency] * $rates[$to], 2), 'currency' => $to] + $ask;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ whose payment page it is

    /**
     * Writes down that this FOSSBilling made a payment page for this invoice, and what it was asked for. A payment counts for an invoice only
     * when its page stands here for that very invoice: the same API key may be used by another site, and a number alone says nothing. What was
     * asked for is kept so that a rate that moves meanwhile changes nothing for the client. True when it stands there afterwards.
     */
    private function remember(Model_Invoice $invoice, string $payment, array $ask): bool
    {
        if ($this->remembered($invoice, $payment) === null) {
            $this->keep((int) $invoice->client_id, 'invoice', (int) $invoice->id, $payment, $ask);
        }

        return $this->remembered($invoice, $payment) !== null;
    }

    private function remembered(Model_Invoice $invoice, string $payment): ?array
    {
        return $this->kept('invoice', (int) $invoice->id, $payment);
    }

    /** The payment pages this FOSSBilling made for an invoice, the oldest first. */
    private function pagesOf(Model_Invoice $invoice): array
    {
        return array_column($this->di['db']->getAll('SELECT meta_key FROM extension_meta WHERE extension = :extension AND rel_type = :type AND rel_id = :id ORDER BY id', [':extension' => 'orderpays', ':type' => 'invoice', ':id' => (string) $invoice->id]), 'meta_key');
    }

    /**
     * The pages of an invoice that the version before made and wrote down nowhere, the oldest first. They are looked for in the two days after the
     * update: a page is open for some hours, and OrderPays tells of a payment for two days. An older one may be of another site with the same API
     * key, or of this one before it was set up anew. Null when OrderPays did not say.
     */
    private function pagesBefore(OrderPaysClient $client, Model_Invoice $invoice): ?array
    {
        $since = $this->since();
        if (!OrderPaysClient::madeBefore(['created_at' => $since], $since, 2)) {
            return [];
        }
        $all = $client->pagesWith(self::PREFIX . $invoice->id);
        if ($all === null) {
            return null;
        }
        $pages = [];
        foreach (array_slice(array_reverse($all), 0, 5) as $id) {
            // What is written down already counts as it stands there.
            if ($this->remembered($invoice, $id) !== null) {
                continue;
            }
            $answer = $client->look(self::PREFIX . $invoice->id, $id);
            if ($answer['http'] === 502) {
                $client->why = $answer['message'];

                return null;
            }
            $inv = $answer['invoice'];
            if ($inv !== null && OrderPaysClient::madeBefore($inv, $since) && strtotime($inv['created_at']) > time() - 2 * 86400) {
                array_unshift($pages, $id);
            }
        }

        return $pages;
    }

    /**
     * Makes sure the moment is known from which every page is written down: when the newest payment page of this key was made, as OrderPays
     * said it when this version first ran here. What is not written down and is newer than that was not made by this FOSSBilling.
     */
    private function ready(OrderPaysClient $client): bool
    {
        if ($this->since() === null) {
            $newest = $client->newestPage();
            if ($newest === null) {
                return false;
            }
            $this->keep(null, 'gateway', (int) ($this->config['gateway_id'] ?? 0), 'since', ['made' => $newest]);
        }

        return $this->since() !== null;
    }

    private function since(): ?string
    {
        return $this->kept('gateway', (int) ($this->config['gateway_id'] ?? 0), 'since')['made'] ?? null;
    }

    /**
     * True when this FOSSBilling made this payment page for this very invoice. A page that was open when the plugin was updated was not
     * written down by the version before: it has the number without a mark and is not newer than the newest page there was then. It counts,
     * and is written down now.
     */
    private function isOwn(Model_Invoice $invoice, array $inv): bool
    {
        return $this->remembered($invoice, $inv['id']) !== null
            || ($inv['order_id'] === self::PREFIX . $invoice->id && OrderPaysClient::madeBefore($inv, $this->since())
                && $this->remember($invoice, $inv['id'], ['amount' => (float) $inv['amount'], 'currency' => $inv['currency'], 'invoice_total' => (float) $inv['amount'], 'invoice_currency' => $inv['currency']]));
    }

    /** Keeps something in the table FOSSBilling has for what its extensions want to remember. */
    private function keep(?int $client, string $type, int $id, string $key, array $value): void
    {
        $this->di['db']->exec('INSERT INTO extension_meta (client_id, extension, rel_type, rel_id, meta_key, meta_value, created_at, updated_at) VALUES (:client, :extension, :type, :id, :key, :value, :now, :now2)', [
            ':client' => $client, ':extension' => 'orderpays', ':type' => $type, ':id' => (string) $id, ':key' => $key,
            ':value' => json_encode($value), ':now' => date('Y-m-d H:i:s'), ':now2' => date('Y-m-d H:i:s'),
        ]);
    }

    private function kept(string $type, int $id, string $key): ?array
    {
        $value = $this->di['db']->getCell('SELECT meta_value FROM extension_meta WHERE extension = :extension AND rel_type = :type AND rel_id = :id AND meta_key = :key ORDER BY id', [':extension' => 'orderpays', ':type' => $type, ':id' => (string) $id, ':key' => $key]);
        $value = json_decode((string) $value, true);

        return is_array($value) ? $value : null;
    }

    // ------------------------------------------------------------------ hearing of a payment

    /** Called by ipn.php when OrderPays has news, and again when an admin presses "Process" on the transaction. */
    public function processTransaction($api_admin, $id, $data, $gateway_id): bool
    {
        $tx = $this->di['db']->getExistingModelById('Transaction', $id);
        $get = is_array($data['get'] ?? null) ? $data['get'] : [];
        $order = is_string($get['op_order'] ?? null) ? $get['op_order'] : '';
        $token = is_string($get['op_token'] ?? null) ? $get['op_token'] : '';

        $client = $this->client();
        $raw = (string) ($data['http_raw_post_data'] ?? '');
        $listen = function () use ($client, $order, $token, $raw): array {
            $heard = $client->hear($order, $token, $raw);

            return $heard['invoice'] !== null && !$this->ready($client) ? ['http' => 502, 'message' => 'Could not confirm with OrderPays', 'invoice' => null] : $heard;
        };
        $heard = $listen();
        foreach ($this->isAnswered() ? self::WAITS : [] as $seconds) {
            if ($heard['http'] < 500) {
                break;
            }
            sleep($seconds);
            $heard = $listen();
        }
        $number = OrderPaysClient::numberOf(self::PREFIX, $order);
        if ($heard['http'] !== 200 || $number === null) {
            throw $this->refusal($tx, $heard['message'], $heard['http'] === 200 ? 400 : $heard['http']);
        }
        if ($heard['invoice'] === null) {
            return $this->close($tx, Model_Transaction::STATUS_ERROR, $heard['message']);
        }

        // One notification at a time for each invoice, whatever mark its number has, so a payment is never recorded twice.
        $lock = 'orderpays:' . substr(hash('sha256', $client->token(self::PREFIX . $number)), 0, 40);
        if ((int) $this->di['db']->getCell('SELECT GET_LOCK(:name, :seconds)', [':name' => $lock, ':seconds' => $this->isAnswered() ? 60 : 15]) !== 1) {
            throw $this->refusal($tx, 'Another notification for this invoice is being handled', 503);
        }
        try {
            return $this->settle($tx, (int) $number, $heard['invoice']);
        } catch (Throwable $e) {
            throw $this->refusal($tx, 'Payment ' . $heard['invoice']['id'] . ' could not be recorded: ' . $e->getMessage(), 503);
        } finally {
            $this->di['db']->getCell('SELECT RELEASE_LOCK(:name)', [':name' => $lock]);
        }
    }

    /** Writes into FOSSBilling what OrderPays says about one of its invoices. It can be called any number of times. */
    private function settle(Model_Transaction $tx, int $invoiceId, array $inv): bool
    {
        $db = $this->di['db'];
        if (!OrderPaysClient::isPaid($inv) && !OrderPaysClient::isPart($inv)) {
            // Expired, or paid only in part and taken back: nothing to record, and no line in the list of transactions.
            $db->trash($tx);

            return true;
        }
        // More than was asked for, in a coin whose price moves, is not recorded: it would be money on the client's balance, at a price for the
        // coin that was fixed before it was sent. The owner settles it, and reads of it once for each sum.
        $more = OrderPaysClient::tooMuch($inv);
        $paid = OrderPaysClient::isPaid($inv) ? max($more === null ? (float) $inv['received'] : 0, (float) $inv['amount']) : (float) $inv['received'];
        $tx->invoice_id = $invoiceId;
        $tx->txn_id = $inv['id'];
        $tx->txn_status = $inv['status'];
        $tx->amount = number_format($paid, 2, '.', '');
        $tx->currency = $inv['currency'];
        $tx->type = 'payment';
        $db->store($tx);

        // Read now that the lock is held: another notification may have changed it a moment ago.
        $invoice = $db->findOne('Invoice', 'id = :id', [':id' => $invoiceId]);
        if (!$invoice instanceof Model_Invoice) {
            return $this->close($tx, Model_Transaction::STATUS_ERROR, 'Invoice not found');
        }
        // Where nothing is recorded the owner reads all that came; where it is, what counts and what does not.
        $came = 'OrderPays received ' . $inv['received'] . ' ' . $inv['currency'] . ' (' . $inv['id'] . ')';
        $received = $tx->amount . ' ' . $inv['currency'];
        $rest = $more === null ? '' : ' ' . $more['more'] . ' ' . $inv['currency'] . ' more was sent than asked for, in ' . $more['coins']
            . '. It was not recorded and is not on the client\'s balance. Please settle it with the client yourself.';
        $done = $received . ' received with OrderPays' . ($more === null ? '' : ' (' . $inv['id'] . ').' . $rest);
        $credited = $this->credited($invoice, $inv['id']);
        if (!$credited && !$this->isOwn($invoice, $inv)) {
            return $this->note($tx, $invoice, Model_Transaction::STATUS_ERROR, $came . ', and it was not recorded: its payment page is not one that this FOSSBilling made for this invoice. Please check whether it belongs to another site that uses the same API key.');
        }
        if (OrderPaysClient::isPart($inv) && $invoice->status === Model_Invoice::STATUS_UNPAID) {
            return $this->note($tx, $invoice, Model_Transaction::STATUS_PROCESSED, 'Part payment with OrderPays: ' . $received . ' of ' . $inv['amount'] . ' ' . $inv['currency'] . ' has arrived (' . $inv['id'] . '). The invoice is marked paid when the rest arrives.');
        }

        // The money goes to the client's balance, and the invoice is paid from it: the way of every gateway of FOSSBilling.
        // The line on the balance also tells whether this payment was recorded before, by this transaction or by another.
        if ($credited && $invoice->status !== Model_Invoice::STATUS_UNPAID) {
            if ($credited === (int) $tx->id) {
                return $this->close($tx, Model_Transaction::STATUS_PROCESSED, $done);
            }

            return $more === null ? $this->drop($tx) : $this->note($tx, $invoice, Model_Transaction::STATUS_PROCESSED, $done);
        }
        if (!$credited) {
            $why = $this->whyNot($invoice, $inv);
            if ($why !== '') {
                return $this->note($tx, $invoice, Model_Transaction::STATUS_ERROR, $came . ', and it was not recorded: ' . $why);
            }
            $ask = $this->remembered($invoice, $inv['id']);
            $rate = $ask !== null && $ask['invoice_currency'] === self::currency($invoice) && $inv['currency'] !== $ask['invoice_currency'] ? $ask['invoice_total'] / $ask['amount'] : 1;
            $client = $db->getExistingModelById('Client', $invoice->client_id, 'Client not found');
            $this->di['mod_service']('Client')->addFunds($client, round($paid * $rate, 2), self::WHAT . $inv['id'], ['type' => 'transaction', 'rel_id' => $tx->id]);
        }

        $service = $this->di['mod_service']('Invoice');
        if (!$invoice->approved) {
            $service->approveInvoice($invoice, ['use_credits' => false]);
        }
        if ($service->isInvoiceTypeDeposit($invoice)) {
            // An invoice for adding funds: the funds are on the balance already.
            $service->markAsPaid($invoice);
        } else {
            $service->payInvoiceWithCredits($invoice);
        }
        $invoice = $db->findOne('Invoice', 'id = :id', [':id' => $invoiceId]);
        if ($invoice->status !== Model_Invoice::STATUS_PAID) {
            return $this->note($tx, $invoice, Model_Transaction::STATUS_ERROR, 'OrderPays received ' . $received . ' (' . $inv['id'] . '). It is on the client\'s balance, but the balance does not cover the invoice.' . $rest);
        }

        return $more === null ? $this->close($tx, Model_Transaction::STATUS_PROCESSED, $done) : $this->note($tx, $invoice, Model_Transaction::STATUS_PROCESSED, $done);
    }

    /** The transaction that put this payment on the client's balance, 0 when it is not there. */
    private function credited(Model_Invoice $invoice, string $payment): int
    {
        return (int) $this->di['db']->getCell('SELECT rel_id FROM client_balance WHERE client_id = :client AND type = :type AND description = :what', [':client' => $invoice->client_id, ':type' => 'transaction', ':what' => self::WHAT . $payment]);
    }

    /** Why a payment in full must not close this invoice. Empty when it may. */
    private function whyNot(Model_Invoice $invoice, array $inv): string
    {
        if ($invoice->status === Model_Invoice::STATUS_PAID) {
            return 'the invoice is paid already.';
        }
        if ($invoice->status !== Model_Invoice::STATUS_UNPAID) {
            return 'the invoice is ' . $invoice->status . '.';
        }
        $total = $this->total($invoice);
        $currency = self::currency($invoice);
        if (!in_array($currency, OrderPaysClient::currencies(), true)) {
            $ask = $this->remembered($invoice, $inv['id']);
            if ($ask === null || $ask['invoice_currency'] !== $currency || $total > $ask['invoice_total'] + 0.001) {
                return 'the invoice has changed since the client went to pay.';
            }
            $total = $ask['amount'];
            $currency = $ask['currency'];
        }

        return OrderPaysClient::covers($inv, $total, $currency) ? '' : 'it does not cover the invoice as it is now.';
    }

    /** Ends a transaction with a note for the owner, on it and on the invoice. The same news is told once. */
    private function note(Model_Transaction $tx, Model_Invoice $invoice, string $status, string $text): bool
    {
        $told = (int) $this->di['db']->getCell('SELECT COUNT(*) FROM `transaction` WHERE id <> :id AND invoice_id = :invoice AND note = :text', [':id' => $tx->id, ':invoice' => $invoice->id, ':text' => $text]);
        if ($told > 0) {
            return $this->drop($tx);
        }
        if ($tx->note !== $text) {
            $this->di['mod_service']('Invoice')->addNote($invoice, $text);
            $this->di['logger']->setChannel('billing')->warn('Invoice %s: %s', $invoice->id, $text);
        }

        return $this->close($tx, $status, $text);
    }

    private function close(Model_Transaction $tx, string $status, string $text): bool
    {
        $tx->status = $status;
        $tx->error = $status === Model_Transaction::STATUS_ERROR ? $text : '';
        $tx->error_code = null;
        $tx->note = $text;
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);

        return true;
    }

    /** News that was recorded before: the transaction made for the repeated notification goes away again. */
    private function drop(Model_Transaction $tx): bool
    {
        $this->di['db']->trash($tx);

        return true;
    }

    /**
     * Ends a transaction that was not recorded. OrderPays sends its notification again when it is answered with an error, and FOSSBilling
     * answers with the code of the exception; before 0.8 with 200, unless the code is set here. Once FOSSBilling has answered nobody
     * asks again: the transaction stays in the list as an error, and the admin's "Process" button tries it once more.
     */
    private function refusal(Model_Transaction $tx, string $why, int $http): Payment_Exception
    {
        $this->close($tx, Model_Transaction::STATUS_ERROR, $why);
        if ($http >= 500) {
            $this->di['logger']->setChannel('billing')->err('OrderPays, transaction %s: %s', $tx->id, $why);
        }
        if ($this->isNotification() && !headers_sent()) {
            http_response_code($http);
        }

        return new Payment_Exception($why, null, $http);
    }

    private function isNotification(): bool
    {
        return basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'ipn.php';
    }

    /** Under PHP-FPM FOSSBilling 0.8 answers a JSON notification with 200 first, and handles it after that. */
    private function isAnswered(): bool
    {
        return $this->isNotification() && headers_sent();
    }

    // ------------------------------------------------------------------ small things

    private function client(): OrderPaysClient
    {
        $version = defined('FOSSBilling\Version::VERSION') ? (string) constant('FOSSBilling\Version::VERSION') : '';

        return new OrderPaysClient($this->config['api_key'] ?? '', self::URL, 'FOSSBilling/' . $version);
    }

    private function total(Model_Invoice $invoice): float
    {
        return round((float) $this->di['mod_service']('Invoice')->getTotalWithTax($invoice), 2);
    }

    private static function currency(Model_Invoice $invoice): string
    {
        return strtoupper(trim((string) $invoice->currency));
    }

    /** The language the client sees this FOSSBilling in. */
    private function locale(): string
    {
        try {
            return FOSSBilling\i18n::getActiveLocale($this->di['request']);
        } catch (TypeError) {
            // Before 0.8 the request is not passed.
            return FOSSBilling\i18n::getActiveLocale();
        }
    }

    /** Before 0.8 FOSSBilling puts the client's session into the return addresses. It is nobody else's business. */
    private static function withoutSession(string $url): string
    {
        return rtrim((string) preg_replace('/(?<=[?&])restore_session=[^&#]*&?/', '', $url), '?&');
    }

    private function sentence(string $text): string
    {
        return '<p>' . self::e($this->say($text)) . '</p>';
    }

    /** A sentence for the client: as FOSSBilling's own translation has it, or as ours has it, or in English. */
    private function say(string $text): string
    {
        $said = __trans($text);
        if ($said !== $text) {
            return $said;
        }
        $ours = require __DIR__ . '/lib/texts.php';

        return $ours[OrderPaysClient::locale($this->locale())][$text] ?? $text;
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
