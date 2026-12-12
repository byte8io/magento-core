<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\Core\Logger\Processor;

use Magento\Framework\App\Config\ScopeConfigInterface;

use function is_array;
use function is_bool;
use function is_numeric;
use function is_object;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_replace;
use function str_contains;
use function str_replace;
use function strlen;
use function strtolower;

/**
 * Monolog processor that masks credentials and personal data before a record
 * reaches any handler (log file, rotated file, log-over-email).
 *
 * Credentials (passwords, access/refresh tokens, Authorization headers) are
 * always masked. Personal data (names, addresses, e-mail, phone, bank details)
 * is masked unless switched off under Byte8 > Core > Developer Settings, for
 * the rare case where an address or contact mapping has to be debugged.
 *
 * Identifiers, amounts, SKUs, statuses and country/state IDs are left intact so
 * the log stays useful for tracing a sync.
 *
 * Accepts both Monolog 2 (array) and Monolog 3 (LogRecord) records, so it is
 * deliberately not typed against Monolog's ProcessorInterface.
 */
class RedactSensitiveData
{
    public const XML_PATH_IS_ACTIVE_PERSONAL_DATA_MASKING = 'byte8_core/dev/is_active_log_personal_data_masking';

    public const MASK = '[REDACTED]';

    /**
     * Credential keys, always masked. Compared lower-cased with "_" and "-" removed.
     */
    private const SECRET_KEYS = [
        'password' => true,
        'passwd' => true,
        'username' => true,
        'token' => true,
        'accesstoken' => true,
        'refreshtoken' => true,
        'idtoken' => true,
        'apitoken' => true,
        'apikey' => true,
        'authorization' => true,
        'auth' => true,
        'bearer' => true,
        'secret' => true,
        'clientsecret' => true,
        'licensekey' => true,
    ];

    /**
     * A key containing one of these is a credential, whatever its prefix.
     */
    private const SECRET_KEY_FRAGMENTS = ['password', 'secret', 'accesstoken', 'refreshtoken'];

    /**
     * Personal-data keys, covering PlentyONE payloads (name1-4, address1-4,
     * postalCode, town) and Magento ones (firstname, street, postcode, city).
     */
    private const PERSONAL_KEYS = [
        'firstname' => true,
        'lastname' => true,
        'middlename' => true,
        'fullname' => true,
        'name1' => true,
        'name2' => true,
        'name3' => true,
        'name4' => true,
        'address1' => true,
        'address2' => true,
        'address3' => true,
        'address4' => true,
        'street' => true,
        'housenumber' => true,
        'postalcode' => true,
        'postcode' => true,
        'zip' => true,
        'zipcode' => true,
        'town' => true,
        'city' => true,
        'email' => true,
        'phone' => true,
        'phonenumber' => true,
        'telephone' => true,
        'mobile' => true,
        'fax' => true,
        'company' => true,
        'companyname' => true,
        'contactperson' => true,
        'birthday' => true,
        'birthdayat' => true,
        'dob' => true,
        'dateofbirth' => true,
        'iban' => true,
        'bic' => true,
        'vatnumber' => true,
        'vatid' => true,
        'taxvat' => true,
        'taxidnumber' => true,
        'postnumber' => true,
        // PlentyONE contact record
        'privatephone' => true,
        'privatefax' => true,
        'privatemobile' => true,
        'ebayname' => true,
        'paypalpayerid' => true,
        'klarnapersonalid' => true,
        'dhlpostident' => true,
    ];

    /**
     * A key containing one of these carries personal data (customer_email,
     * billing_firstname, ...). Numeric and boolean values are left alone so
     * flags such as is_active_order_email keep their value.
     */
    private const PERSONAL_KEY_FRAGMENTS = ['email', 'firstname', 'lastname', 'telephone', 'phone'];

    /**
     * PlentyONE payment property type IDs that describe the payer
     * (sender name, e-mail, bank and account details, recipient).
     */
    private const PAYMENT_PERSONAL_PROPERTY_TYPE_IDS = [
        11 => true, 12 => true, 13 => true, 14 => true, 15 => true, 16 => true,
        17 => true, 18 => true, 19 => true, 20 => true, 21 => true,
    ];

    private const MAX_DEPTH = 24;

    /**
     * @var bool|null
     */
    private ?bool $maskPersonalData = null;

    /**
     * @param ScopeConfigInterface $scopeConfig
     */
    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * @param array|\Monolog\LogRecord $record
     * @return array|\Monolog\LogRecord
     */
    public function __invoke($record)
    {
        try {
            if (is_array($record)) {
                $record['message'] = $this->redactString((string) ($record['message'] ?? ''));
                if (!empty($record['context']) && is_array($record['context'])) {
                    $record['context'] = $this->redactArray($record['context']);
                }
                if (!empty($record['extra']) && is_array($record['extra'])) {
                    $record['extra'] = $this->redactArray($record['extra']);
                }
                return $record;
            }

            if (is_object($record) && method_exists($record, 'with')) {
                return $record->with(
                    message: $this->redactString((string) $record->message),
                    context: $this->redactArray($record->context),
                    extra: $this->redactArray($record->extra)
                );
            }
        } catch (\Throwable $e) {
            // Masking must never break logging or the process being logged.
            return $record;
        }

        return $record;
    }

    /**
     * @param array $data
     * @param string $parentKey Normalised key the array is stored under
     * @param bool $insidePayment Whether an ancestor key is a payment payload
     * @param int $depth
     * @return array
     */
    private function redactArray(array $data, string $parentKey = '', bool $insidePayment = false, int $depth = 0): array
    {
        if ($depth > self::MAX_DEPTH) {
            return $data;
        }

        if ($this->isPersonalTypedValue($data, $parentKey, $insidePayment)) {
            $data['value'] = self::MASK;
        }

        foreach ($data as $key => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            $normalizedKey = is_string($key) ? $this->normalizeKey($key) : $parentKey;
            $childInsidePayment = $insidePayment || (is_string($key) && $this->isPaymentKey($key));

            if (is_string($key) && $this->isSensitiveKey($normalizedKey, $value)) {
                $data[$key] = self::MASK;
            } elseif (is_array($value)) {
                $data[$key] = $this->redactArray($value, $normalizedKey, $childInsidePayment, $depth + 1);
            } elseif (is_string($value)) {
                $data[$key] = $this->redactString($value, $normalizedKey, $childInsidePayment, $depth + 1);
            }
        }

        return $data;
    }

    /**
     * PlentyONE stores contact/address options and payment properties as
     * {"typeId": n, "value": "..."} pairs, so the key alone says nothing.
     * Contact and address options are all personal (phone, e-mail, VAT number,
     * contact person, post number); payment properties only for payer types.
     *
     * @param array $data
     * @param string $parentKey
     * @param bool $insidePayment
     * @return bool
     */
    private function isPersonalTypedValue(array $data, string $parentKey, bool $insidePayment): bool
    {
        if (!$this->isPersonalDataMasked()
            || !isset($data['typeId'], $data['value'])
            || $data['value'] === ''
            || is_array($data['value'])
        ) {
            return false;
        }

        if ($parentKey === 'options') {
            return true;
        }

        return $insidePayment && isset(self::PAYMENT_PERSONAL_PROPERTY_TYPE_IDS[(int) $data['typeId']]);
    }

    /**
     * Whether a key marks a payment payload: a "payment(s)" node, or a REST
     * route such as /rest/payments/1/properties used as the context key. The
     * query string is ignored so /rest/orders?with[]=payments does not count.
     *
     * @param string $key
     * @return bool
     */
    private function isPaymentKey(string $key): bool
    {
        $path = strtolower(explode('?', $key, 2)[0]);

        return $path === 'payment' || $path === 'payments' || str_contains($path, '/payments');
    }

    /**
     * @param string $key Normalised key
     * @param mixed $value
     * @return bool
     */
    private function isSensitiveKey(string $key, $value): bool
    {
        if (isset(self::SECRET_KEYS[$key])) {
            return true;
        }

        foreach (self::SECRET_KEY_FRAGMENTS as $fragment) {
            if (str_contains($key, $fragment)) {
                return true;
            }
        }

        if (!$this->isPersonalDataMasked()) {
            return false;
        }

        if (isset(self::PERSONAL_KEYS[$key])) {
            return true;
        }

        if (is_bool($value) || is_numeric($value)) {
            return false;
        }

        foreach (self::PERSONAL_KEY_FRAGMENTS as $fragment) {
            if (str_contains($key, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mask credentials and e-mail addresses inside free text, including JSON
     * that was serialised into a string before it was logged.
     *
     * Request and response bodies are logged as serialised JSON strings; those
     * are decoded, masked like any other payload and encoded again, so the
     * personal-data keys inside them are covered too.
     *
     * @param string $value
     * @param string $parentKey Normalised key the string is stored under
     * @param bool $insidePayment
     * @param int $depth
     * @return string
     */
    private function redactString(
        string $value,
        string $parentKey = '',
        bool $insidePayment = false,
        int $depth = 0
    ): string {
        if ($value === '') {
            return $value;
        }

        $first = $value[0];
        $last = $value[strlen($value) - 1];
        if (($first === '{' && $last === '}') || ($first === '[' && $last === ']')) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $encoded = json_encode(
                    $this->redactArray($decoded, $parentKey, $insidePayment, $depth),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
                );

                return $encoded === false ? $value : $encoded;
            }
        }

        if (str_contains($value, 'earer ') || str_contains($value, 'asic ')) {
            $value = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i', '$1 ' . self::MASK, $value) ?? $value;
        }

        if (str_contains($value, '"')) {
            $value = preg_replace(
                '/(\\\\?"(?:password|passwd|access_?token|refresh_?token|id_?token|client_?secret|authorization)\\\\?"\s*:\s*\\\\?")[^"\\\\]+/i',
                '$1' . self::MASK,
                $value
            ) ?? $value;
        }

        if ($this->isPersonalDataMasked() && str_contains($value, '@')) {
            $value = preg_replace(
                '/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}/',
                self::MASK,
                $value
            ) ?? $value;
        }

        return $value;
    }

    /**
     * @param string $key
     * @return string
     */
    private function normalizeKey(string $key): string
    {
        return str_replace(['_', '-'], '', strtolower($key));
    }

    /**
     * Personal-data masking is on unless explicitly disabled. Read lazily and
     * once; a failure to read config keeps masking on.
     *
     * @return bool
     */
    private function isPersonalDataMasked(): bool
    {
        if ($this->maskPersonalData === null) {
            try {
                $value = $this->scopeConfig->getValue(self::XML_PATH_IS_ACTIVE_PERSONAL_DATA_MASKING);
                $this->maskPersonalData = $value === null || $value === '' || (bool) (int) $value;
            } catch (\Throwable $e) {
                $this->maskPersonalData = true;
            }
        }

        return $this->maskPersonalData;
    }
}
