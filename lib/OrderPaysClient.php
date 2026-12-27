<?php
/**
 * OrderPays client, shared by every OrderPays plugin.
 *
 * This one file holds everything a plugin must not get wrong: what is sent, what is believed and what is refused.
 *  - A notification is never believed. It only says "look again": what a plugin records comes from asking OrderPays with the shop's own key.
 *  - An invoice counts for an order only when the shop itself wrote down, when the invoice was made, that it is this order's. The same key
 *    may be in several shops, and a shop may be built anew and count its orders from one again: a number alone says nothing.
 *  - The address OrderPays is given for an order carries a token made from the API key, so nobody else can make the shop look.
 *  - A buyer is only ever sent on to OrderPays itself, or shown its payment box.
 *  - Every request goes over https with the certificate checked. A plain http address works for this same machine only, which is how it is tested.
 *
 * It needs PHP 7.1 or newer with the curl extension, and nothing else.
 */

if (!class_exists('OrderPaysClient', false)) {

final class OrderPaysClient
{
    const VERSION = '1.1.1';

    /** @var string */
    private $key;
    /** @var string */
    private $base;
    /** @var string */
    private $agent;
    /** @var string why newestPage() or pagesWith() had nothing to say, as when the key is wrong: for the shop's log, never for the buyer */
    public $why = '';

    /**
     * @param string $apiKey the key from the API page of an OrderPays account
     * @param string $base   the address of OrderPays, as the plugin was downloaded with it
     * @param string $platform the shop system this runs in, such as "WooCommerce/9.4". Letters, digits, dots, dashes and slashes.
     */
    public function __construct($apiKey, $base, $platform = 'PHP')
    {
        $this->key = trim((string) $apiKey);
        $this->base = rtrim(trim((string) $base), '/');
        $this->agent = 'OrderPays-Plugin/' . self::VERSION . ' ' . substr(preg_replace('~[^A-Za-z0-9./ -]+~', '', (string) $platform), 0, 60);
    }

    // ------------------------------------------------------------------ what a plugin may offer

    /** The currencies an OrderPays invoice can be priced in. */
    public static function currencies()
    {
        return array('USD', 'EUR', 'GBP');
    }

    /** True for a key that is complete. Whether it works is known only after the first call. */
    public static function keyLooksRight($key)
    {
        return preg_match('/^op_(test|live)_\w{40}$/', trim((string) $key)) === 1;
    }

    /** "fr_FR", "fr-FR", "fr" or "french" as one of the languages the payment page speaks; English for any other. */
    public static function locale($language)
    {
        $name = strtolower(trim((string) $language));
        $words = array('english' => 'en', 'arabic' => 'ar', 'french' => 'fr', 'francais' => 'fr', 'spanish' => 'es', 'espanol' => 'es', 'italian' => 'it', 'italiano' => 'it');
        $code = isset($words[$name]) ? $words[$name] : substr($name, 0, 2);
        return in_array($code, array('en', 'ar', 'fr', 'es', 'it'), true) ? $code : 'en';
    }

    /** An amount the way OrderPays wants it, "1234.50", or null when it cannot be an invoice (under one, or over a hundred thousand). */
    public static function amount($value)
    {
        if (!is_numeric($value)) {
            return null;
        }
        $value = round((float) $value, 2);
        return $value >= 1 && $value <= 100000 ? number_format($value, 2, '.', '') : null;
    }

    /** One line of plain text with at most this many characters. Text that is not valid UTF-8 becomes empty. */
    public static function text($text, $max)
    {
        $clean = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', strip_tags((string) $text)));
        return preg_match('/^.{0,' . (int) $max . '}/us', $clean, $cut) === 1 ? trim($cut[0]) : '';
    }

    /** https only. This same machine may be called over http, which is how plugins are tested. */
    public static function safeUrl($url, $allowLocal = false)
    {
        $p = parse_url((string) $url);
        if (!is_array($p) || empty($p['scheme']) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
            return false;
        }
        if ($p['scheme'] === 'https') {
            return true;
        }
        return $allowLocal && $p['scheme'] === 'http' && in_array($p['host'], array('127.0.0.1', 'localhost'), true);
    }

    /** True when OrderPays itself runs on this machine, as on a developer's computer. Only then may the shop's own address be a local one. */
    public function isLocal()
    {
        return strpos($this->base, 'http://') === 0 && self::safeUrl($this->base, true);
    }

    // ------------------------------------------------------------------ the address OrderPays calls

    /** The token of one order. It is made from the API key: only this shop can make it, and only OrderPays is ever told it. */
    public function token($order)
    {
        return substr(hash_hmac('sha256', 'notify|' . $order, 'orderpays-plugin|' . $this->key), 0, 40);
    }

    public function tokenIsRight($order, $token)
    {
        return self::keyLooksRight($this->key) && is_string($order) && $order !== '' && is_string($token) && hash_equals($this->token($order), $token);
    }

    /**
     * The address to give OrderPays for an order: the plugin's own receiver, with the order and its token added.
     * Empty when the shop is not on https. The buyer can still pay then, but the shop is not told.
     */
    public function notifyUrl($receiver, $order)
    {
        if (!self::safeUrl($receiver, $this->isLocal())) {
            return '';
        }
        return $receiver . (strpos($receiver, '?') === false ? '?' : '&') . 'op_order=' . rawurlencode($order) . '&op_token=' . $this->token($order);
    }

    // ------------------------------------------------------------------ whose invoice it is

    /**
     * A short mark for the number a shop gives an order at OrderPays ("WC-1042-3fa9c1e2b7"), so that two shops with the same key do not
     * give out the same numbers. It is made from something another shop cannot have: a secret of the order itself, or the place of the
     * shop's own address for OrderPays (see place()). It keeps numbers apart and proves nothing: see the "own" of start().
     */
    public static function mark($of, $length = 6)
    {
        return substr(hash('sha256', 'orderpays-mark|' . $of), 0, max(4, min(16, (int) $length)));
    }

    /** Where an address leads: its host and path, without "www.", without http or https and without what follows the "?". No two shops share it. */
    public static function place($url)
    {
        $p = parse_url((string) $url);
        $host = is_array($p) && isset($p['host']) ? strtolower($p['host']) : '';
        return (strpos($host, 'www.') === 0 ? substr($host, 4) : $host) . (isset($p['port']) ? ':' . $p['port'] : '') . rtrim(isset($p['path']) ? $p['path'] : '', '/');
    }

    /**
     * The shop's own number out of the number OrderPays knows an order by: "1042" for "WC-1042" and for "WC-1042-3fa9c1e2b7", null for
     * anything else. The mark is not compared: whether an invoice is the order's own is what the shop wrote down when it made it.
     */
    public static function numberOf($prefix, $order)
    {
        return is_string($order) && preg_match('/^' . preg_quote((string) $prefix, '/') . '(\d{1,18})(?:-[A-Za-z0-9]{1,40})?$/D', $order, $m) === 1 ? $m[1] : null;
    }

    /** "WC-1042" for "WC-1042-3fa9c1e2b7" and for "WC-1042", and "BLESTA-C7-0a1b2c3d4e5f" for the same with a mark behind it. */
    private static function withoutMark($order)
    {
        return preg_replace('/^(.*-(?:\d+|C\d+-[0-9a-f]{12}))-[A-Za-z0-9]+$/D', '$1', $order);
    }

    /**
     * For a plugin that begins to write its pages down only now: when the newest page of this key was made, by the clock of OrderPays.
     * Asked once and kept. Empty when there is no page yet, null when OrderPays did not say: then it is asked again the next time.
     */
    public function newestPage()
    {
        $answer = $this->call('GET', '/v1/invoices?mine=1&limit=1');
        if ($answer['status'] !== 200 || !isset($answer['json']['data']) || !is_array($answer['json']['data'])) {
            $this->why = $answer['error'] !== '' ? $answer['error'] : 'OrderPays did not say which payment pages there are';
            return null;
        }
        $last = reset($answer['json']['data']);
        return is_array($last) && isset($last['created_at']) && is_string($last['created_at']) ? $last['created_at'] : '';
    }

    /**
     * True for a page that may be from before the plugin wrote its pages down: not newer than the newest one there was then ($since, from
     * newestPage()), and that is not long ago. Such a page was open when the plugin was updated, and its payment still has to count. Ten
     * minutes are allowed, because the files of a plugin do not all change at one moment. After a week, a page that is not written down
     * counts for nothing.
     */
    public static function madeBefore(array $inv, $since, $days = 7)
    {
        $made = isset($inv['created_at']) && is_string($inv['created_at']) ? strtotime($inv['created_at']) : false;
        $then = is_string($since) && $since !== '' ? strtotime($since) : false;
        return $made !== false && $then !== false && $made <= $then + 600 && time() <= $then + $days * 86400;
    }

    /**
     * The ids of the pages this key has for a number, for the "own" of start(). Only for a shop system that gives a plugin no place to
     * write its pages down, and only with a number whose mark no other shop has. Null when OrderPays did not say.
     */
    public function pagesWith($order)
    {
        $answer = $this->call('GET', '/v1/invoices?mine=1&limit=20&order_id=' . rawurlencode($order));
        if ($answer['status'] !== 200 || !isset($answer['json']['data']) || !is_array($answer['json']['data'])) {
            $this->why = $answer['error'] !== '' ? $answer['error'] : 'OrderPays did not say which payment pages there are';
            return null;
        }
        $ids = array();
        foreach ($answer['json']['data'] as $page) {
            if (is_array($page) && isset($page['id'], $page['order_id']) && $page['order_id'] === $order) {
                array_unshift($ids, $page['id']);
            }
        }
        return $ids;
    }

    // ------------------------------------------------------------------ starting a payment

    /**
     * Gives the payment page for an order: the one already open for it, or a new one.
     *
     * @param array $o order (your own number for it, with a prefix and a mark: "WC-1042-3fa9c1e2b7"), amount and currency; and, all optional,
     *                 own (the ids of the OrderPays invoices that the shop wrote down for this very order when they were made, oldest first.
     *                 Only these are ever used again: without it every call makes a new page),
     *                 description, locale, success, cancel, notify, attempt (changes whenever the buyer may be given a new page),
     *                 known (a function that says how much of this OrderPays invoice your books have already: true for all of it, false for
     *                 nothing, or the sum, "10.00", when they take parts. What they have pays nothing a second time: the same amount
     *                 again is a new payment. Without it an order that was paid leads to its paid page)
     * @return array url (empty when it did not work), id (write it down for the order before the buyer is sent anywhere), amount, currency,
     *               made (when OrderPays made it), error (for the shop's log, never for the buyer), status; and, for the payment box, next
     *               (where the buyer goes once it is paid, empty to stay) and locale
     */
    public function start(array $o)
    {
        $order = isset($o['order']) ? (string) $o['order'] : '';
        $amount = self::amount(isset($o['amount']) ? $o['amount'] : null);
        $currency = isset($o['currency']) ? strtoupper(trim((string) $o['currency'])) : '';
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,60}$/', $order)) {
            return self::failed('The order number is missing or has characters OrderPays does not take');
        }
        if ($amount === null || !in_array($currency, self::currencies(), true)) {
            return self::failed('The amount or the currency cannot be paid with OrderPays');
        }

        $locale = self::locale(isset($o['locale']) ? $o['locale'] : 'en');
        $next = !empty($o['success']) && self::safeUrl($o['success'], $this->isLocal()) ? (string) $o['success'] : '';
        $give = function (array $inv, $status) use ($next, $locale) {
            return array('url' => $inv['payment_url'], 'id' => $inv['id'], 'amount' => $inv['amount'], 'currency' => $inv['currency'], 'made' => isset($inv['created_at']) ? (string) $inv['created_at'] : '', 'error' => '', 'status' => $status, 'next' => $next, 'locale' => $locale);
        };

        // A page already open for this order is used again, so the buyer never has two addresses to choose from. Only the pages the shop
        // itself wrote down for this very order count: whatever else carries this number may be of another shop with the same key, or of
        // this shop before it was built anew.
        $own = isset($o['own']) && is_array($o['own']) ? array_reverse(array_values(array_unique(array_filter($o['own'], array(__CLASS__, 'isInvoiceId'))))) : array();
        $pages = array();
        // Several pages are one question and not one for each, because a key may ask OrderPays only so often in a minute.
        if (count($own) > 1) {
            $list = $this->call('GET', '/v1/invoices?mine=1&limit=20&order_id=' . rawurlencode($order));
            if ($list['status'] !== 200 || !isset($list['json']['data']) || !is_array($list['json']['data'])) {
                return self::failed($list['error'] !== '' ? $list['error'] : 'OrderPays did not say what became of the pages of ' . $order, $list['status']);
            }
            foreach ($list['json']['data'] as $old) {
                if (is_array($old) && isset($old['id']) && in_array($old['id'], $own, true)) {
                    $pages[$old['id']] = $old;
                }
            }
        }
        // The newest five are asked for one by one when they are not among those: the only one, and one with the number of a version before.
        foreach (array_slice($own, 0, 5) as $id) {
            if (isset($pages[$id])) {
                continue;
            }
            $answer = $this->call('GET', '/v1/invoices/' . $id . '?mine=1');
            if ($answer['status'] === 200 && is_array($answer['json']) && isset($answer['json']['id']) && $answer['json']['id'] === $id) {
                $pages[$id] = $answer['json'];
            } elseif ($answer['status'] !== 404) {
                // Made with another key is "not there", and is left out. Anything else, and nobody knows whether that page is paid:
                // a second page now could be paid as well.
                return self::failed($answer['error'] !== '' ? $answer['error'] : 'OrderPays did not say what became of ' . $id, $answer['status']);
            }
        }
        // The number a page carries must be this order's. Some shops copy what stands on one order onto the next, as for a subscription
        // that is renewed: a page of the order before does not pay this one. Only the mark may be another: there was none before 1.1.0,
        // and one made from the address of the shop changes when the shop moves.
        $bare = self::withoutMark($order);
        $pages = array_filter($pages, function ($old) use ($bare) {
            return isset($old['status'], $old['amount'], $old['currency'], $old['payment_url'], $old['expires_at'], $old['order_id'])
                && is_string($old['order_id']) && self::withoutMark($old['order_id']) === $bare;
        });
        if ($pages) {
            // Paid already, and the shop has not heard of it yet: the buyer is led to that page, which says so. Nobody pays twice. Where the
            // books have a part of it and only the rest is asked for, that is the page on which the rest was just paid.
            foreach ($pages as $old) {
                if (self::isPaid($old) && $old['currency'] === $currency && $this->isOurs($old['payment_url'])) {
                    $known = isset($o['known']) ? call_user_func($o['known'], $old['id']) : false;
                    if ($known !== true && abs((float) $old['amount'] - (float) $known - (float) $amount) < 0.005) {
                        return $give($old, 200);
                    }
                }
            }
            foreach ($pages as $old) {
                // Some shops ask only for what is left once a part is recorded: that is still the same page.
                // The books may be behind: then what they ask for is what is left by their own count.
                $known = $old['status'] === 'underpaid' && isset($o['known']) ? call_user_func($o['known'], $old['id']) : false;
                $rest = $old['status'] === 'underpaid' && isset($old['received']) && (abs((float) $old['amount'] - (float) $old['received'] - (float) $amount) < 0.005
                    || (!is_bool($known) && abs((float) $old['amount'] - (float) $known - (float) $amount) < 0.005));
                // A buyer needs time to pay: a page with nothing on it is not given out in its last ten minutes. One where a part has arrived is
                // used to its end, because the rest belongs there, and another page would ask for the whole again.
                $left = strtotime((string) $old['expires_at']) - time();
                $alive = $old['currency'] === $currency && ($old['amount'] === $amount || $rest) && $left > ($old['status'] === 'underpaid' ? 0 : 600);
                // A transfer on its way, a page waiting for the same amount, or one where part has arrived and the rest is awaited.
                $use = $old['status'] === 'confirming' || ($alive && in_array($old['status'], array('open', 'underpaid'), true));
                if ($use && $this->isOurs($old['payment_url'])) {
                    return $give($old, 200);
                }
            }
        }

        $body = array('amount' => $amount, 'currency' => $currency, 'order_id' => $order, 'locale' => $locale);
        $description = self::text(isset($o['description']) ? $o['description'] : '', 200);
        if ($description !== '') {
            $body['description'] = $description;
        }
        foreach (array('success' => 'success_url', 'cancel' => 'cancel_url', 'notify' => 'callback_url') as $from => $to) {
            if (!empty($o[$from]) && self::safeUrl($o[$from], $this->isLocal())) {
                $body[$to] = (string) $o[$from];
            }
        }
        // Two clicks at the same moment ask for the same thing and get the same page. Whatever changes what is asked for changes the key too.
        $attempt = hash('sha256', json_encode($body) . '|' . (isset($o['attempt']) ? $o['attempt'] : '') . '|' . floor(time() / 1800));
        $made = $this->call('POST', '/v1/invoices', $body, 'plugin-' . substr($attempt, 0, 48));
        // The same request gets the same page for half an hour. One that is not open any more was not made now: it answered an earlier
        // request that looked the same, and it is not among the order's own, or it would have been found above. It is nothing to send a
        // buyer to, and nothing to write down as this order's. Another one is asked for, three times at most, and only an open one is given.
        for ($again = 0; $again < 3 && $made['status'] === 201 && isset($made['json']['id'], $made['json']['status']) && $made['json']['status'] !== 'open'; $again++) {
            $attempt = hash('sha256', $attempt . '|after|' . $made['json']['id']);
            $made = $this->call('POST', '/v1/invoices', $body, 'plugin-' . substr($attempt, 0, 48));
        }
        if ($made['status'] === 201 && isset($made['json']['id'], $made['json']['status'], $made['json']['payment_url']) && $made['json']['status'] === 'open' && $this->isOurs($made['json']['payment_url'])) {
            return $give(array('amount' => $amount, 'currency' => $currency) + $made['json'], 201);
        }
        return self::failed($made['error'] !== '' ? $made['error'] : 'OrderPays gave no open payment page', $made['status']);
    }

    // ------------------------------------------------------------------ paying without leaving the shop

    /**
     * What makes a link to the payment page open the payment over the shop's own page. It goes inside the tag of the link, and boxTag() once
     * behind it. Where our script does not run, the link goes to the payment page like any other.
     *
     * @param array $page what start() gave
     * @return string attributes, escaped, with a space in front; nothing when there is no payment
     */
    public function popOut(array $page)
    {
        return $this->boxed('data-orderpays-pop', 'data-next', $page);
    }

    /** The same for an element of the shop's page in which the payment is drawn. What stands in it is shown where our script does not run. */
    public function drawnIn(array $page)
    {
        return $this->boxed('data-orderpays', 'data-success', $page);
    }

    private function boxed($what, $after, array $page)
    {
        if (empty($page['id']) || !self::isInvoiceId($page['id'])) {
            return '';
        }
        return ' ' . $what . '="' . $page['id'] . '" data-lang="' . self::locale(isset($page['locale']) ? $page['locale'] : 'en') . '"'
            . (empty($page['next']) ? '' : ' ' . $after . '="' . htmlspecialchars($page['next'], ENT_QUOTES, 'UTF-8') . '"');
    }

    /** The address of our script, which draws the payment. */
    public function boxScript()
    {
        return $this->base . '/box.js';
    }

    public function boxTag()
    {
        return '<script src="' . htmlspecialchars($this->boxScript(), ENT_QUOTES, 'UTF-8') . '" async></script>';
    }

    /** What the shop answers when our script asks it which payment a button is for ("data-orderpays-ask"). To be sent as JSON. */
    public static function boxAnswer(array $page)
    {
        return json_encode(array('id' => $page['id'], 'next' => isset($page['next']) ? $page['next'] : ''));
    }

    // ------------------------------------------------------------------ hearing of a payment

    /**
     * Reads a notification and asks OrderPays what is true. Call it with the raw body and the two values from the address.
     *
     * @return array http (the status to answer with), message (the text to answer with) and invoice, which is null unless everything is in order.
     *               OrderPays sends a notification again later unless the answer is 2xx.
     */
    public function hear($order, $token, $rawBody)
    {
        if (!$this->tokenIsRight($order, $token)) {
            return array('http' => 401, 'message' => 'Not from OrderPays', 'invoice' => null);
        }
        $event = strlen((string) $rawBody) <= 65536 ? json_decode((string) $rawBody, true) : null;
        $id = is_array($event) && isset($event['data']['id']) && is_string($event['data']['id']) ? $event['data']['id'] : '';
        if (!self::isInvoiceId($id)) {
            return array('http' => 400, 'message' => 'Not an invoice event', 'invoice' => null);
        }
        return $this->look($order, $id);
    }

    /**
     * Asks OrderPays about one of this order's invoices. Also right for a "check now" button. The answer is as for hear().
     * The order may be a list of numbers: the one the plugin gives it now, and the one it gave before numbers had a mark.
     */
    public function look($order, $id)
    {
        if (!self::isInvoiceId($id)) {
            return array('http' => 400, 'message' => 'Not an invoice', 'invoice' => null);
        }
        $answer = $this->call('GET', '/v1/invoices/' . $id . '?mine=1');
        if ($answer['status'] === 404) {
            return array('http' => 200, 'message' => 'Unknown invoice', 'invoice' => null);
        }
        if ($answer['status'] !== 200 || !is_array($answer['json'])) {
            return array('http' => 502, 'message' => 'Could not confirm with OrderPays', 'invoice' => null);
        }
        $inv = $answer['json'];
        if (!isset($inv['id'], $inv['order_id'], $inv['status'], $inv['amount'], $inv['received'], $inv['currency']) || $inv['id'] !== $id || !in_array($inv['order_id'], (array) $order, true)) {
            return array('http' => 400, 'message' => 'Not this order', 'invoice' => null);
        }
        return array('http' => 200, 'message' => 'ok', 'invoice' => $inv);
    }

    public static function isInvoiceId($id)
    {
        return is_string($id) && preg_match('/^inv_\w{22}$/', $id) === 1;
    }

    /** Paid in full, in time or late. */
    public static function isPaid(array $inv)
    {
        return in_array(isset($inv['status']) ? $inv['status'] : '', array('paid', 'paid_late'), true);
    }

    /** Some money is in, but not all of it. */
    public static function isPart(array $inv)
    {
        return (isset($inv['status']) ? $inv['status'] : '') === 'underpaid' && (float) $inv['received'] > 0;
    }

    /**
     * True when the invoice is paid and covers what the order asks for now: same currency, and not a cent less. An order that was
     * changed after the buyer left for the payment page must not be marked paid with the old amount.
     */
    public static function covers(array $inv, $amount, $currency)
    {
        return self::isPaid($inv) && strtoupper(trim((string) $currency)) === $inv['currency']
            && round((float) $inv['amount'], 2) + 0.001 >= round((float) $amount, 2);
    }

    /**
     * More than an invoice asked for is not always money to book. In USDT and USDC a dollar is a dollar. In any other coin the price
     * was fixed before the coin was sent, so more of it is worth a sum nobody agreed on: that is for the owner to settle with the buyer.
     *
     * @return array|null more (how much more arrived, "20.00", in the currency of the invoice) and coins (what it came in: "BNB",
     *                    "BTC, ETH"); null when nothing more arrived, or all of it came in USDT or USDC
     */
    public static function tooMuch(array $inv)
    {
        $more = round((float) (isset($inv['received']) ? $inv['received'] : 0) - (float) (isset($inv['amount']) ? $inv['amount'] : 0), 2);
        if ($more < 0.01) {
            return null;
        }
        $list = isset($inv['payments']) && is_array($inv['payments']) ? $inv['payments'] : array();
        $coins = array();
        $counted = false;
        foreach ($list as $p) {
            // What is still on its way is not in "received", so it is no part of what is too much.
            if (is_array($p) && isset($p['status']) && $p['status'] !== 'confirmed') {
                continue;
            }
            $counted = true;
            $coin = is_array($p) && isset($p['asset']) && is_string($p['asset']) && preg_match('/^[A-Za-z0-9]{2,10}$/', $p['asset']) ? strtoupper($p['asset']) : '';
            if (!in_array($coin, array('USDT', 'USDC'), true)) {
                // A payment that does not say what it was made in counts as one whose price moves.
                $coins[$coin === '' ? 'a coin OrderPays did not name' : $coin] = true;
            }
        }
        if ($counted && !$coins) {
            return null;
        }
        return array('more' => number_format($more, 2, '.', ''), 'coins' => $coins ? implode(', ', array_keys($coins)) : 'a coin OrderPays did not name');
    }

    // ------------------------------------------------------------------ the wire

    /** Asks OrderPays something small with this key. For the "is my key right" note of a settings page. */
    public function keyWorks()
    {
        $r = $this->call('GET', '/v1/invoices?limit=1&mine=1');
        return array('ok' => $r['status'] === 200, 'error' => $r['error'], 'status' => $r['status']);
    }

    /** A payment page is only ever a page of OrderPays. */
    private function isOurs($url)
    {
        return is_string($url) && strpos($url, $this->base . '/') === 0;
    }

    private static function failed($why, $status = 0)
    {
        return array('url' => '', 'id' => '', 'amount' => '', 'currency' => '', 'error' => (string) $why, 'status' => (int) $status);
    }

    /** Always returns status (0 when nothing answered), json and error. The key never appears in an error. */
    private function call($method, $path, $body = null, $idempotencyKey = null)
    {
        $out = array('status' => 0, 'json' => null, 'error' => '');
        if (!self::safeUrl($this->base, true)) {
            $out['error'] = 'The OrderPays address must start with https://';
            return $out;
        }
        if (!self::keyLooksRight($this->key)) {
            $out['error'] = 'The API key is missing or incomplete';
            return $out;
        }
        if (!function_exists('curl_init')) {
            $out['error'] = 'The curl extension of PHP is missing';
            return $out;
        }
        $headers = array('Authorization: Bearer ' . $this->key, 'Accept: application/json');
        $options = array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => $this->agent,
        );
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $headers[] = 'Content-Type: application/json';
        }
        if ($idempotencyKey !== null) {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, $options);
        $text = curl_exec($ch);
        if ($text === false) {
            $out['error'] = curl_error($ch);
            return $out;
        }
        $out['status'] = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $json = json_decode((string) $text, true);
        if (is_array($json)) {
            $out['json'] = $json;
            if (isset($json['error']['message']) && is_string($json['error']['message'])) {
                $out['error'] = $json['error']['message'];
            }
        }
        if ($out['error'] === '' && ($out['status'] < 200 || $out['status'] > 299)) {
            $out['error'] = 'OrderPays answered ' . $out['status'];
        }
        return $out;
    }
}

}
