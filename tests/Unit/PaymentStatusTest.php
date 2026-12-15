<?php
/**
 * Copyright since 2007 PrestaShop SA and Contributors
 * PrestaShop is an International Registered Trademark & Property of PrestaShop SA
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License version 3.0
 * that is bundled with this package in the file LICENSE.md.
 * It is also available through the world-wide-web at this URL:
 * https://opensource.org/licenses/AFL-3.0
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 * @author    PrestaShop SA and Contributors <contact@prestashop.com>
 * @copyright Since 2007 PrestaShop SA and Contributors
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0
 */

namespace BTiPay\Tests\Unit;

use BTiPay\Client\BtpayClient;
use BTiPay\Client\ClientInterface;
use BTiPay\Command\CommandInterface;
use BTiPay\Exception\CouldNotHandleLocking;
use BTiPay\Helper\OrderLock;
use BTiPay\Request\AmountRequestBuilder;
use BTransilvania\Api\Model\Response\GetOrderStatusResponseModel;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

if (PHP_SAPI !== 'cli') {
    exit;
}

// Run with php -d auto_prepend_file=/path/to/prestashop/vendor/autoload.php phpunit.phar tests/Unit/PaymentStatusTest.php
final class PaymentStatusTest extends TestCase
{
    private ContainerBuilder $services;
    private ClientInterface $client;

    public static function setUpBeforeClass(): void
    {
        if (defined('_PS_VERSION_')) {
            self::markTestSkipped('Run the payment fixtures separately from a bootstrapped store.');
        }
        define('_PS_VERSION_', '9.2.1');
        require_once __DIR__ . '/PaymentFixtures.php';
    }

    protected function setUp(): void
    {
        \Db::$result = 1;
        \Db::$timeouts = 0;
        \Db::$locked = false;
        \Db::$beforeLock = null;
        \Db::$payments = ['card' => [
            'id' => 1, 'order_id' => 7, 'ipay_id' => 'card', 'currency' => 'RON',
            'status' => 'APPROVED', 'amount' => 100, 'capture_amount' => 0,
        ]];
        \Order::$history = [];
        \Order::$state = 15;
        \OrderPayment::$paid = 0;
        \Configuration::$values = [
            'BTIPAY_ENABLED' => 1, 'PS_OS_PAYMENT' => 2, 'PS_OS_ERROR' => 8, 'PS_OS_CANCELED' => 6,
            'BTIPAY_STATUS_AWAITING' => 14, 'BTIPAY_STATUS_APPROVED' => 15, 'BTIPAY_STATUS_PARTIAL_CAPTURE' => 17,
        ];
        $this->services = new ContainerBuilder();
        $loader = new YamlFileLoader($this->services, new FileLocator(__DIR__ . '/../../config'));
        $loader->load('common.yml');
        $this->client = $this->createMock(ClientInterface::class);
        $this->services->set(BtpayClient::class, $this->client);
        $this->services->set('btipay.logger', new Logger('test', [new NullHandler()]));
    }

    private function response(string $status, int $captured = 0): GetOrderStatusResponseModel
    {
        $response = new GetOrderStatusResponseModel();
        $response->fromArray([
            'orderNumber' => '7-test', 'currency' => 946, 'amount' => 10000, 'errorCode' => '0',
            'cardAuthInfo' => (object) ['pan' => null],
            'paymentAmountInfo' => (object) [
                'paymentState' => $status, 'depositedAmount' => $captured, 'approvedAmount' => 10000,
            ],
        ]);

        return $response;
    }

    public function testAmountIsRoundedToWholeBani(): void
    {
        self::assertSame(['amount' => 7999], (new AmountRequestBuilder())->build(['amount' => 79.99]));
    }

    /** @dataProvider approvalCases */
    public function testApprovalSendsOnlyOneStatusUpdate(bool $webhookFirst, int $custom, int $expected): void
    {
        \Order::$state = 14;
        \Db::$payments['card']['status'] = 'PENDING';
        \Configuration::$values['BTIPAY_APPROVED_ORDER_STATUS'] = $custom;
        $approved = $this->response('APPROVED');
        $this->client->method('getPaymentDetails')->willReturn($approved);
        $webhook = function () {
            $this->services->get('btipay.webhook.service')->executeWebhook((object) [
                'operation' => 'approved', 'status' => 1, 'mdOrder' => 'card',
            ]);
        };
        if ($webhookFirst) {
            $webhook();
        }
        $this->services->get('btipay.payment_details.handler')->handle(
            ['ipayId' => 'card', 'saveCard' => false], $approved
        );
        if (!$webhookFirst) {
            $webhook();
        }

        self::assertSame([$expected], \Order::$history);
        self::assertSame('APPROVED', \Db::$payments['card']['status']);
    }

    public function approvalCases(): array
    {
        return [
            'return uses default' => [false, 0, 15],
            'return uses merchant setting' => [false, 2, 2],
            'webhook first' => [true, 2, 15],
        ];
    }

    public function testPartialReturnUsesTheConfiguredCaptureState(): void
    {
        \Order::$state = 14;
        \Configuration::$values['BTIPAY_PARTIAL_CAPTURE_ORDER_STATUS'] = 18;
        $this->services->get('btipay.payment_details.handler')->handle(
            ['ipayId' => 'card', 'saveCard' => false], $this->response('DEPOSITED', 4000)
        );

        self::assertSame([18], \Order::$history);
        self::assertEquals(40, \OrderPayment::$paid);
    }

    public function testCaptureUsesPaymentStateIfBothPartialSettingsAreMissing(): void
    {
        unset(\Configuration::$values['BTIPAY_STATUS_PARTIAL_CAPTURE']);
        self::assertSame(2, $this->services->get('btipay.config')->getCaptureOrderStatus(40, 100));
    }

    public function testReturnPreservesCaptureCompletedWhileWaitingForLock(): void
    {
        \Db::$beforeLock = function () {
            \Db::$payments['card']['status'] = 'DEPOSITED';
            \Db::$payments['card']['capture_amount'] = 40;
            \Order::$state = 17;
            \OrderPayment::$paid = 40;
        };
        $this->services->get('btipay.payment_details.handler')->handle(
            ['ipayId' => 'card', 'saveCard' => false], $this->response('APPROVED')
        );

        self::assertSame('DEPOSITED', \Db::$payments['card']['status']);
        self::assertEquals(40, \Db::$payments['card']['capture_amount']);
        self::assertEquals(40, \OrderPayment::$paid);
        self::assertSame([], \Order::$history);
    }

    /** @dataProvider captureCases */
    public function testCaptureUsesSameStateAndPaymentInEitherOrder(bool $webhookFirst, int $amount, int $expected, int $custom): void
    {
        \Configuration::$values['BTIPAY_PARTIAL_CAPTURE_ORDER_STATUS'] = $custom;
        $approved = $this->response('APPROVED');
        $deposit = $this->response('DEPOSITED', $amount * 100);
        $this->client->method('getPaymentDetails')->willReturnOnConsecutiveCalls($approved, $deposit);
        $webhook = function () {
            $this->services->get('btipay.webhook.service')->executeWebhook((object) [
                'operation' => 'deposited', 'status' => 1, 'mdOrder' => 'card',
            ]);
        };
        $command = $this->createMock(CommandInterface::class);
        $command->expects(self::once())->method('execute')->willReturnCallback(function () use ($webhook, $webhookFirst, $deposit) {
            if ($webhookFirst) {
                $webhook();
            }

            return $deposit;
        });
        $this->services->set('btipay.capture.command', $command);
        $this->services->get('btipay.capture.service')->execute(['order' => new \Order(7)], 'btipay_api_payment_handle', $amount);
        if (!$webhookFirst) {
            $webhook();
        }

        self::assertSame([$expected], \Order::$history);
        self::assertEquals($amount, \OrderPayment::$paid);
        self::assertSame('DEPOSITED', \Db::$payments['card']['status']);
    }

    public function captureCases(): array
    {
        return [
            'partial webhook first' => [true, 40, 17, 0],
            'partial admin first' => [false, 40, 17, 0],
            'custom partial webhook first' => [true, 40, 18, 18],
            'custom partial admin first' => [false, 40, 18, 18],
            'full webhook first' => [true, 100, 2, 0],
            'full admin first' => [false, 100, 2, 0],
        ];
    }

    public function testAdminDoesNotOverwriteNewerWebhookAmount(): void
    {
        $this->client->method('getPaymentDetails')->willReturn($this->response('APPROVED'));
        $command = $this->createMock(CommandInterface::class);
        $command->expects(self::once())->method('execute')->willReturnCallback(function () {
            self::assertFalse(\Db::$locked);
            \Db::$payments['card']['status'] = 'DEPOSITED';
            \Db::$payments['card']['capture_amount'] = 100;
            \OrderPayment::$paid = 100;
            \Order::$state = 2;

            return $this->response('DEPOSITED', 4000);
        });
        $this->services->set('btipay.capture.command', $command);
        $this->services->get('btipay.capture.service')->execute(['order' => new \Order(7)], 'btipay_api_payment_handle', 40);

        self::assertEquals(100, \Db::$payments['card']['capture_amount']);
        self::assertEquals(100, \OrderPayment::$paid);
        self::assertSame([], \Order::$history);
    }

    public function testAdminRetriesOnlyTheLocalLockAfterBankSuccess(): void
    {
        \Db::$timeouts = 1;
        $this->client->method('getPaymentDetails')->willReturn($this->response('APPROVED'));
        $command = $this->createMock(CommandInterface::class);
        $command->expects(self::once())->method('execute')->willReturn($this->response('REVERSED'));
        $this->services->set('btipay.cancel.command', $command);
        $this->services->get('btipay.cancel.service')->execute(['order' => new \Order(7)], 'btipay_api_payment_handle');
        $this->services->get('btipay.webhook.service')->executeWebhook((object) [
            'operation' => 'reversed', 'status' => 1, 'mdOrder' => 'card',
        ]);

        self::assertSame([6], \Order::$history);
        self::assertSame('REVERSED', \Db::$payments['card']['status']);
    }

    public function testReturnDoesNotPersistAnythingWhenLockFails(): void
    {
        \Db::$result = 0;
        \Order::$state = 14;
        \Db::$payments['card']['status'] = 'PENDING';
        try {
            $this->services->get('btipay.payment_details.handler')->handle(
                ['ipayId' => 'card', 'saveCard' => false], $this->response('DEPOSITED', 10000)
            );
            self::fail('Expected lock acquisition to fail.');
        } catch (CouldNotHandleLocking $e) {
            self::assertSame('PENDING', \Db::$payments['card']['status']);
            self::assertSame(0, \OrderPayment::$paid);
            self::assertSame([], \Order::$history);
        }
    }

    public function testReturnUsesCardAndLoyaltyAmountsForFullCapture(): void
    {
        \Order::$state = 14;
        $card = $this->response('DEPOSITED', 7999);
        $card->fromArray(['attributes' => [(object) ['name' => 'loyalties', 'value' => 'LOY:points']]] + $card->toArray());
        $points = $this->response('DEPOSITED', 2001);
        $points->fromArray(['currency' => 777, 'amount' => 2001] + $points->toArray());
        $this->client->expects(self::once())->method('getPaymentDetails')->willReturn($points);
        $this->services->get('btipay.payment_details.handler')->handle(['ipayId' => 'card', 'saveCard' => false], $card);

        self::assertSame([2], \Order::$history);
        self::assertEquals(100, \OrderPayment::$paid);
        self::assertSame('LOY', \Db::$payments['points']['currency']);
    }

    public function testWebhookCannotSavePaymentWithoutLock(): void
    {
        \Db::$result = 0;
        $this->client->method('getPaymentDetails')->willReturn($this->response('DEPOSITED', 4000));
        try {
            $this->services->get('btipay.webhook.service')->executeWebhook((object) [
                'operation' => 'deposited', 'status' => 1, 'mdOrder' => 'card',
            ]);
            self::fail('Expected lock acquisition to fail.');
        } catch (CouldNotHandleLocking $e) {
            self::assertSame('APPROVED', \Db::$payments['card']['status']);
            self::assertSame([], \Order::$history);
        }
    }

    public function testLateApprovalPreservesTheNewerLoyaltyCapture(): void
    {
        \Db::$payments['points'] = [
            'id' => 2, 'order_id' => 7, 'ipay_id' => 'points', 'currency' => 'LOY',
            'status' => 'DEPOSITED', 'amount' => 20, 'capture_amount' => 20,
        ];
        $card = $this->response('APPROVED');
        $card->fromArray(['attributes' => [(object) ['name' => 'loyalties', 'value' => 'LOY:points']]] + $card->toArray());
        $points = $this->response('DEPOSITED', 1000);
        $points->fromArray(['currency' => 777, 'amount' => 2000] + $points->toArray());
        $this->client->method('getPaymentDetails')->willReturnOnConsecutiveCalls($card, $points);
        $this->services->get('btipay.webhook.service')->executeWebhook((object) [
            'operation' => 'approved', 'status' => 1, 'mdOrder' => 'card',
        ]);

        self::assertEquals(20, \Db::$payments['points']['capture_amount']);
    }

    public function testLateApprovalCannotUndoDepositWhileFetchingDetails(): void
    {
        $this->client->method('getPaymentDetails')->willReturnCallback(function () {
            self::assertFalse(\Db::$locked);
            \Db::$payments['card']['status'] = 'DEPOSITED';
            \Db::$payments['card']['capture_amount'] = 100;
            \Order::$state = 2;

            return $this->response('APPROVED');
        });
        $this->services->get('btipay.webhook.service')->executeWebhook((object) [
            'operation' => 'approved', 'status' => 1, 'mdOrder' => 'card',
        ]);

        self::assertSame('DEPOSITED', \Db::$payments['card']['status']);
        self::assertSame([], \Order::$history);
    }

    public function testExceptionReleasesTheOrderLock(): void
    {
        try {
            OrderLock::run(7, function () {
                self::assertTrue(\Db::$locked);
                throw new \LogicException('Update failed');
            });
        } catch (\LogicException $e) {
            self::assertFalse(\Db::$locked);
        }
    }

    /** @dataProvider lockFailures */
    public function testUnavailableLockNeverRunsOrderUpdate($result): void
    {
        \Db::$result = $result;
        $this->expectException(CouldNotHandleLocking::class);
        OrderLock::run(7, function () {
            self::fail('Order updated without owning the lock.');
        });
    }

    public function lockFailures(): array
    {
        return [[0], [null], [false]];
    }
}
