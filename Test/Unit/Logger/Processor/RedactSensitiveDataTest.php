<?php
/**
 * Copyright © Byte8 Ltd. All rights reserved.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace Byte8\Core\Test\Unit\Logger\Processor;

use Byte8\Core\Logger\Processor\RedactSensitiveData;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

class RedactSensitiveDataTest extends TestCase
{
    private const MASK = RedactSensitiveData::MASK;

    public function testMasksPlentyOrderExportPayloadButKeepsIdentifiers(): void
    {
        $context = $this->process([
            '__REQUEST__' => [
                'contact' => [
                    'number' => '000123',
                    'typeId' => 1,
                    'firstName' => 'Erika',
                    'lastName' => 'Mustermann',
                    'gender' => 'female',
                    'plentyId' => 68478,
                    'options' => [['typeId' => 2, 'subTypeId' => 4, 'value' => 'erika@example.com', 'priority' => 0]],
                ],
                'address' => [[
                    'name1' => 'Firma GmbH',
                    'name2' => 'Erika',
                    'name3' => 'Mustermann',
                    'address1' => 'Hauptstr.',
                    'address2' => '5',
                    'postalCode' => '10115',
                    'town' => 'Berlin',
                    'countryId' => 1,
                    'stateId' => null,
                    'options' => [['typeId' => 4, 'value' => '+49 30 123456'], ['typeId' => 5, 'value' => 'e@x.de']],
                ]],
                'order' => [
                    'typeId' => 1,
                    'statusId' => 5.0,
                    'orderItems' => [[
                        'itemVariationId' => 13776,
                        'orderItemName' => 'Liquid 10ml',
                        'properties' => [['typeId' => 11, 'value' => 'keep-me'], ['typeId' => 2, 'value' => '6']],
                    ]],
                ],
                'payment' => [
                    'amount' => '104.9500',
                    'mopId' => 5,
                    'properties' => [
                        ['typeId' => 1, 'value' => 'TX-123'],
                        ['typeId' => 3, 'value' => 'Order 000250285'],
                        ['typeId' => 11, 'value' => 'Erika Mustermann'],
                        ['typeId' => 12, 'value' => 'erika@example.com'],
                        ['typeId' => 18, 'value' => 'DE02120300000000202051'],
                    ],
                ],
            ],
        ]);

        $request = $context['__REQUEST__'];
        $this->assertSame(self::MASK, $request['contact']['firstName']);
        $this->assertSame(self::MASK, $request['contact']['lastName']);
        $this->assertSame(self::MASK, $request['contact']['options'][0]['value']);
        $this->assertSame('000123', $request['contact']['number']);
        $this->assertSame('female', $request['contact']['gender']);
        $this->assertSame(68478, $request['contact']['plentyId']);

        $address = $request['address'][0];
        foreach (['name1', 'name2', 'name3', 'address1', 'address2', 'postalCode', 'town'] as $key) {
            $this->assertSame(self::MASK, $address[$key], $key);
        }
        $this->assertSame(self::MASK, $address['options'][0]['value']);
        $this->assertSame(self::MASK, $address['options'][1]['value']);
        $this->assertSame(1, $address['countryId']);
        $this->assertNull($address['stateId']);

        // Order item properties share the typeId/value shape but are not personal.
        $item = $request['order']['orderItems'][0];
        $this->assertSame('Liquid 10ml', $item['orderItemName']);
        $this->assertSame('keep-me', $item['properties'][0]['value']);
        $this->assertSame(13776, $item['itemVariationId']);

        $properties = $request['payment']['properties'];
        $this->assertSame('TX-123', $properties[0]['value']);
        $this->assertSame('Order 000250285', $properties[1]['value']);
        $this->assertSame(self::MASK, $properties[2]['value']);
        $this->assertSame(self::MASK, $properties[3]['value']);
        $this->assertSame(self::MASK, $properties[4]['value']);
        $this->assertSame('104.9500', $request['payment']['amount']);
    }

    public function testMasksCredentialsEvenWhenPersonalDataMaskingIsOff(): void
    {
        $context = $this->process(
            [
                'uri' => 'https://example.plentymarkets-cloud01.com/rest/login',
                'method' => 'POST',
                'params' => ['username' => 'api-user', 'password' => 's3cret', 'refresh_token' => 'abc.def.ghi'],
                'headers' => ['Authorization' => 'Bearer eyJhbGciOiJSUzI1NiJ9.payload.sig'],
                'access_token' => 'eyJ0eXAiOiJKV1Qi',
                'tokenType' => 'Bearer',
                'token_expires_in' => 86400,
                'firstName' => 'Erika',
                'customer_email' => 'erika@example.com',
            ],
            false
        );

        $this->assertSame(self::MASK, $context['params']['username']);
        $this->assertSame(self::MASK, $context['params']['password']);
        $this->assertSame(self::MASK, $context['params']['refresh_token']);
        $this->assertSame(self::MASK, $context['headers']['Authorization']);
        $this->assertSame(self::MASK, $context['access_token']);
        $this->assertSame('Bearer', $context['tokenType']);
        $this->assertSame(86400, $context['token_expires_in']);
        $this->assertSame('POST', $context['method']);
        // Personal data stays readable when the merchant switched masking off.
        $this->assertSame('Erika', $context['firstName']);
        $this->assertSame('erika@example.com', $context['customer_email']);
    }

    public function testMasksSecretsAndEmailsInsideStrings(): void
    {
        $processor = $this->createProcessor(true);
        $record = $processor(new LogRecord(
            new \DateTimeImmutable(),
            'order',
            Level::Debug,
            'Mail to erika@example.com failed, header "Authorization: Bearer abcDEF123456.xyz"',
            ['raw' => '{"password":"s3cret","orderId":12,"access_token":"tok-1234567"}', 'escaped' => '{\"refreshToken\":\"r-1\"}']
        ));

        $this->assertSame(
            'Mail to ' . self::MASK . ' failed, header "Authorization: Bearer ' . self::MASK . '"',
            $record->message
        );
        $this->assertSame(
            '{"password":"' . self::MASK . '","orderId":12,"access_token":"' . self::MASK . '"}',
            $record->context['raw']
        );
        $this->assertSame('{\"refreshToken\":\"' . self::MASK . '\"}', $record->context['escaped']);
    }

    public function testMasksPersonalDataInsideSerialisedRequestAndResponseBodies(): void
    {
        $orderRoute = '/rest/orders?orderIds=7838&with[]=addresses&with[]=payments&with[]=payments.properties';
        $context = $this->process([
            $orderRoute => [
                'response_header' => ['content-type' => 'application/json'],
                'response_body_full' => json_encode([
                    'page' => 1,
                    'entries' => [[
                        'id' => 7838,
                        'referrerId' => 9.0,
                        'properties' => [['typeId' => 11, 'value' => 'order-property']],
                        'contactReceiver' => [
                            'id' => 5,
                            'firstName' => 'Erika',
                            'fullName' => 'Erika Mustermann',
                            'privatePhone' => '030123456',
                        ],
                        'addresses' => [[
                            'id' => 77,
                            'name2' => 'Erika',
                            'address1' => 'Hauptstr.',
                            'postalCode' => '10115',
                            'town' => 'Berlin',
                            'countryId' => 1,
                            'options' => [['typeId' => 4, 'value' => '+49 30 123456']],
                        ]],
                        'payments' => [[
                            'id' => 9,
                            'properties' => [['typeId' => 1, 'value' => 'TX-1'], ['typeId' => 11, 'value' => 'Erika M.']],
                        ]],
                    ]],
                ], JSON_PRESERVE_ZERO_FRACTION),
            ],
            '/rest/payments/9/properties' => [
                'request' => '{"paymentId":9,"typeId":11,"value":"Erika Mustermann"}',
            ],
            'note' => '{not json}',
        ]);

        $body = json_decode($context[$orderRoute]['response_body_full'], true);
        $entry = $body['entries'][0];
        $this->assertSame(7838, $entry['id']);
        $this->assertSame(9.0, $entry['referrerId']);
        // The route's query string mentions payments, but order properties are not payer data.
        $this->assertSame('order-property', $entry['properties'][0]['value']);
        $this->assertSame(self::MASK, $entry['contactReceiver']['firstName']);
        $this->assertSame(self::MASK, $entry['contactReceiver']['fullName']);
        $this->assertSame(self::MASK, $entry['contactReceiver']['privatePhone']);
        $this->assertSame(5, $entry['contactReceiver']['id']);
        foreach (['name2', 'address1', 'postalCode', 'town'] as $key) {
            $this->assertSame(self::MASK, $entry['addresses'][0][$key], $key);
        }
        $this->assertSame(1, $entry['addresses'][0]['countryId']);
        $this->assertSame(self::MASK, $entry['addresses'][0]['options'][0]['value']);
        $this->assertSame('TX-1', $entry['payments'][0]['properties'][0]['value']);
        $this->assertSame(self::MASK, $entry['payments'][0]['properties'][1]['value']);

        $this->assertSame(
            '{"paymentId":9,"typeId":11,"value":"' . self::MASK . '"}',
            $context['/rest/payments/9/properties']['request']
        );
        $this->assertSame('{not json}', $context['note']);
    }

    public function testKeyFragmentsDoNotMaskFlagsAndEmptyValuesStayVisible(): void
    {
        $context = $this->process([
            'is_active_order_email' => 1,
            'customer_email' => 'erika@example.com',
            'billing_firstname' => 'Erika',
            'email' => '',
            'postcode' => null,
            'street' => ['Hauptstr. 5', '2. OG'],
            'item_name' => 'Liquid',
        ]);

        $this->assertSame(1, $context['is_active_order_email']);
        $this->assertSame(self::MASK, $context['customer_email']);
        $this->assertSame(self::MASK, $context['billing_firstname']);
        $this->assertSame('', $context['email']);
        $this->assertNull($context['postcode']);
        $this->assertSame(self::MASK, $context['street']);
        $this->assertSame('Liquid', $context['item_name']);
    }

    public function testSupportsMonolog2ArrayRecords(): void
    {
        $processor = $this->createProcessor(true);
        $record = $processor([
            'message' => 'Token Bearer abcdefgh12345678 rejected',
            'context' => ['password' => 'x', 'town' => 'Berlin', 'id' => 5],
            'extra' => [],
            'level' => 100,
        ]);

        $this->assertSame('Token Bearer ' . self::MASK . ' rejected', $record['message']);
        $this->assertSame(['password' => self::MASK, 'town' => self::MASK, 'id' => 5], $record['context']);
        $this->assertSame(100, $record['level']);
    }

    private function process(array $context, bool $maskPersonalData = true): array
    {
        $processor = $this->createProcessor($maskPersonalData);

        return $processor(
            new LogRecord(new \DateTimeImmutable(), 'order', Level::Debug, 'plenty_order_export', $context)
        )->context;
    }

    private function createProcessor(bool $maskPersonalData): RedactSensitiveData
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')
            ->with(RedactSensitiveData::XML_PATH_IS_ACTIVE_PERSONAL_DATA_MASKING)
            ->willReturn($maskPersonalData ? '1' : '0');

        return new RedactSensitiveData($scopeConfig);
    }
}
