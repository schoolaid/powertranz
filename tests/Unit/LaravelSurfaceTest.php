<?php
namespace SchoolAid\Powertranz\Tests\Unit;

use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use SchoolAid\Powertranz\Entities\PowertranzCreditCard;
use SchoolAid\Powertranz\PowertranzServiceProvider;
use SchoolAid\Powertranz\Requests\PowertranzBody;
use SchoolAid\Powertranz\Tests\UnitTestCase;

/**
 * Offline coverage of the Laravel APIs this package calls: the service
 * provider's config merge, and Validator::make + ValidationException in the
 * body builders. None of these tests reach the gateway, so they run on any
 * supported Laravel version without credentials.
 */
class LaravelSurfaceTest extends UnitTestCase
{
    private const TXN = '0b9f3c1e-6a5d-4f3e-9c3b-2f1d8e7a6b5c';

    // Public Visa test number (Luhn-valid); the second differs in the last digit.
    private const VISA_TEST = '4012000000020071';
    private const VISA_BAD_LUHN = '4012000000020072';

    protected function getPackageProviders($app)
    {
        return [PowertranzServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['powertranz.callback' => 'https://merchant.example/cb']);
    }

    public function testProviderMergesPackageConfig()
    {
        // gateway_key is set only by the package config, not by UnitTestCase.
        $this->assertArrayHasKey('gateway_key', config('powertranz'));
    }

    public function testValidCardBuildsTheSaleBody()
    {
        $card = new PowertranzCreditCard('7', self::VISA_TEST, '123', '2905', 'José Núñez');
        $body = PowertranzBody::fromCreditCard($card, self::TXN, false, 12.5);

        $this->assertSame(self::TXN, $body['TransactionIdentifier']);
        $this->assertSame(12.5, $body['TotalAmount']);
        $this->assertSame(self::VISA_TEST, $body['Source']['CardPan']);
        $this->assertArrayNotHasKey('Token', $body['Source']);
        $this->assertSame('Jose Nunez', $body['Source']['CardholderName']);
        $this->assertSame('https://merchant.example/cb', $body['ExtendedData']['MerchantResponseUrl']);
    }

    public function testTokenSkipsCardNumberValidation()
    {
        $body = PowertranzBody::powertranzBody(self::TXN, 'INT-1', 'tok-abc', '', '2905', 'Ana', 'Guatemala', 5);

        $this->assertSame('tok-abc', $body['Source']['Token']);
        $this->assertArrayNotHasKey('CardPan', $body['Source']);
    }

    /**
     * @dataProvider invalidSaleInputs
     */
    #[DataProvider('invalidSaleInputs')]
    public function testInvalidSaleInputThrowsValidationException(array $fields, array $args)
    {
        try {
            PowertranzBody::powertranzBody(...$args);
            $this->fail('expected a ValidationException on '.implode(', ', $fields));
        } catch (ValidationException $e) {
            $this->assertSame($fields, array_keys($e->errors()));
        }
    }

    public static function invalidSaleInputs(): array
    {
        return [
            'transaction id is not a uuid' => [['transactionId'], ['not-a-uuid', 'INT-1', self::VISA_TEST, '123', '2905', 'Ana', 'Guatemala', 5]],
            // The CVV rule reads the brand from the number, so a bad number fails both.
            'card number fails Luhn' => [['cardPan', 'cardCvv'], [self::TXN, 'INT-1', self::VISA_BAD_LUHN, '123', '2905', 'Ana', 'Guatemala', 5]],
            'expiry month 13' => [['cardExpiration'], [self::TXN, 'INT-1', self::VISA_TEST, '123', '2913', 'Ana', 'Guatemala', 5]],
            'cvv too short' => [['cardCvv'], [self::TXN, 'INT-1', self::VISA_TEST, '12', '2905', 'Ana', 'Guatemala', 5]],
            'order id empty' => [['orderId'], [self::TXN, '', self::VISA_TEST, '123', '2905', 'Ana', 'Guatemala', 5]],
            'transaction id empty' => [['transactionId'], ['', 'INT-1', self::VISA_TEST, '123', '2905', 'Ana', 'Guatemala', 5]],
            'expiry empty' => [['cardExpiration'], [self::TXN, 'INT-1', self::VISA_TEST, '123', '', 'Ana', 'Guatemala', 5]],
        ];
    }

    public function testRiskMgmtBodyCarriesTheReference()
    {
        $body = PowertranzBody::riskMgmtPowertranzBody(self::TXN, 'ref-9', self::VISA_TEST, '123', '2905', 'Ana');

        $this->assertSame(0, $body['TotalAmount']);
        $this->assertSame(self::VISA_TEST, $body['Source']['CardPan']);
        $this->assertSame('https://merchant.example/cb?referenceId=ref-9', $body['ExtendedData']['MerchantResponseUrl']);
    }

    /**
     * @dataProvider invalidRiskInputs
     */
    #[DataProvider('invalidRiskInputs')]
    public function testInvalidRiskInputThrowsValidationException(array $fields, array $args)
    {
        try {
            PowertranzBody::riskMgmtPowertranzBody(...$args);
            $this->fail('expected a ValidationException on '.implode(', ', $fields));
        } catch (ValidationException $e) {
            $this->assertSame($fields, array_keys($e->errors()));
        }
    }

    public static function invalidRiskInputs(): array
    {
        return [
            'transaction id is not a uuid' => [['transactionId'], ['not-a-uuid', 'ref-9', self::VISA_TEST, '123', '2905', 'Ana']],
            'card number fails Luhn' => [['cardPan', 'cardCvv'], [self::TXN, 'ref-9', self::VISA_BAD_LUHN, '123', '2905', 'Ana']],
            'cvv too short' => [['cardCvv'], [self::TXN, 'ref-9', self::VISA_TEST, '12', '2905', 'Ana']],
            'expiry month 13' => [['cardExpiration'], [self::TXN, 'ref-9', self::VISA_TEST, '123', '2913', 'Ana']],
            'transaction id empty' => [['transactionId'], ['', 'ref-9', self::VISA_TEST, '123', '2905', 'Ana']],
            'expiry empty' => [['cardExpiration'], [self::TXN, 'ref-9', self::VISA_TEST, '123', '', 'Ana']],
        ];
    }
}
