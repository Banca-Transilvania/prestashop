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
use BTiPay\Request\OrderBundleRequestBuilder;
use BTransilvania\Api\Model\Response\GetOrderStatusResponseModel;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

if (!defined('_PS_VERSION_')) {
    exit;
}

// Run each test file separately so the fixtures and PrestaShop do not both define ObjectModel.
final class PaymentStatusTest extends TestCase
{
    private ContainerBuilder $services;
    private ClientInterface $client;

    public static function setUpBeforeClass(): void
    {
        if (PHP_SAPI !== 'cli' || defined('_DB_NAME_') || class_exists('ObjectModel', false) || class_exists('Db', false)) {
            self::markTestSkipped('Run the payment fixtures separately from a bootstrapped store.');
        }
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
        \Order::$onStatusUpdate = null;
        \OrderHistory::$events = [];
        \Order::$state = 15;
        \OrderPayment::$paid = 0;
        \Configuration::$values = [
            'BTIPAY_ENABLED' => 1, 'PS_OS_PAYMENT' => 2, 'PS_OS_ERROR' => 8, 'PS_OS_CANCELED' => 6,
            'PS_OS_OUTOFSTOCK_UNPAID' => 42, 'PS_OS_OUTOFSTOCK_PAID' => 43,
            'BTIPAY_STATUS_AWAITING' => 14, 'BTIPAY_STATUS_APPROVED' => 15, 'BTIPAY_STATUS_PARTIAL_CAPTURE' => 17,
        ];
        $this->services = new ContainerBuilder();
        $loader = new YamlFileLoader($this->services, new FileLocator(__DIR__ . '/../../config'));
        $loader->load('admin/services.yml');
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

    public function testCityKeepsOnlyCompleteCharactersWithinFortyBytes(): void
    {
        $request = (new OrderBundleRequestBuilder())->build(['orderId' => 7]);
        $details = $request['orderBundle']['customerDetails'];
        self::assertSame(str_repeat('a', 39), $details['deliveryInfo']['city']);
        self::assertSame(str_repeat('a', 38) . 'ș', $details['billingInfo']['city']);
        self::assertNotFalse(json_encode($request));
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
        self::assertSame([['history', true], ['email', false]], \OrderHistory::$events);
        self::assertEquals(40, \OrderPayment::$paid);
    }

    /** @dataProvider unsafePartialStates */
    public function testPartialCaptureNeverMarksTheInvoicePaid(int $custom, int $installed, array $expected): void
    {
        \Configuration::$values['BTIPAY_PARTIAL_CAPTURE_ORDER_STATUS'] = $custom;
        \Configuration::$values['BTIPAY_STATUS_PARTIAL_CAPTURE'] = $installed;
        $this->client->method('getPaymentDetails')->willReturnOnConsecutiveCalls(
            $this->response('DEPOSITED', 4000), $this->response('DEPOSITED', 10000)
        );
        $this->depositWebhook();
        self::assertSame($expected, \Order::$history);
        self::assertEquals(40, \OrderPayment::$paid);
        $this->depositWebhook();
        self::assertSame(array_merge($expected, [2]), \Order::$history);
        self::assertEquals(100, \OrderPayment::$paid);
    }

    public function unsafePartialStates(): array
    {
        return [
            'payment accepted' => [2, 17, [17]],
            'custom paid' => [43, 17, [17]],
            'missing merchant state' => [999, 17, [17]],
            'both missing' => [0, 0, []],
            'both paid' => [43, 2, []],
        ];
    }

    public function testPartialReturnPreservesStateWhenNoUnpaidStateExists(): void
    {
        unset(\Configuration::$values['BTIPAY_STATUS_PARTIAL_CAPTURE']);
        $this->services->get('btipay.payment_details.handler')->handle(
            ['ipayId' => 'card', 'saveCard' => false], $this->response('DEPOSITED', 4000)
        );
        self::assertSame([], \Order::$history);
        self::assertEquals(40, \OrderPayment::$paid);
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

    /** @dataProvider adminRecoveryCases */
    public function testAdminRetryRepairsTheOrderWithoutRepeatingTheBankAction(
        string $action, string $status, int $approved, int $amount, int $expectedState
    ): void {
        $after = $this->response($status, $action === 'capture' ? $amount * 100 : 0);
        $after->paymentAmountInfo->approvedAmount = $approved;
        $this->client->method('getPaymentDetails')->willReturnOnConsecutiveCalls($this->response('APPROVED'), $after);
        $command = $this->createMock(CommandInterface::class);
        $command->expects(self::once())->method('execute')->willReturn($after);
        $this->services->set("btipay.$action.command", $command);
        $service = $this->services->get("btipay.$action.service");
        \Db::$timeouts = 2;
        try {
            $service->execute(['order' => new \Order(7)], 'btipay_api_payment_handle', $amount);
            self::fail('Expected both local lock attempts to time out.');
        } catch (CouldNotHandleLocking $e) {
            self::assertSame('APPROVED', \Db::$payments['card']['status']);
        }

        $service->execute(['order' => new \Order(7)], 'btipay_api_payment_handle', $amount);
        self::assertSame($status, \Db::$payments['card']['status']);
        self::assertEquals($amount, \Db::$payments['card'][$action . '_amount']);
        self::assertEquals($action === 'capture' ? $amount : 0, \OrderPayment::$paid);
        self::assertSame([$expectedState], \Order::$history);
        self::assertSame([['history', true], ['email', false]], \OrderHistory::$events);
    }

    public function adminRecoveryCases(): array
    {
        return [
            'no remaining approval' => ['capture', 'DEPOSITED', 0, 100, 2],
            'retained approval' => ['capture', 'DEPOSITED', 10000, 100, 2],
            'partial deposit' => ['capture', 'DEPOSITED', 6000, 40, 17],
            'cancellation' => ['cancel', 'REVERSED', 0, 100, 6],
        ];
    }

    /** @dataProvider completedCaptureDetails */
    public function testAlreadyCapturedCardCannotBeCapturedAgain(string $status, int $deposited): void
    {
        \Db::$payments['card']['status'] = 'DEPOSITED';
        \Db::$payments['card']['capture_amount'] = 100;
        $this->client->method('getPaymentDetails')->willReturn($this->response($status, $deposited));
        $command = $this->createMock(CommandInterface::class);
        $command->expects(self::never())->method('execute');
        $this->services->set('btipay.capture.command', $command);
        $this->services->get('btipay.capture.service')->execute(['order' => new \Order(7)], 'btipay_api_payment_handle', 100);
        self::assertEquals(100, \OrderPayment::$paid);
    }

    public function completedCaptureDetails(): array
    {
        return [
            'retained approval' => ['DEPOSITED', 10000],
            'stale deposit' => ['DEPOSITED', 4000],
            'stale approval' => ['APPROVED', 0],
        ];
    }

    public function testAdminRepairsBothDepositsAfterTheCardLockTimesOut(): void
    {
        \Db::$payments['card']['amount'] = 60;
        \Db::$payments['points'] = [
            'id' => 2, 'order_id' => 7, 'ipay_id' => 'points', 'currency' => 'LOY',
            'status' => 'DEPOSITED', 'amount' => 40, 'capture_amount' => 40,
        ];
        [$card, $points] = $this->splitDetails('DEPOSITED', 4000);
        $this->client->method('getPaymentDetails')->willReturnOnConsecutiveCalls($card, $points);
        $command = $this->createMock(CommandInterface::class);
        $command->expects(self::never())->method('execute');
        $this->services->set('btipay.capture.command', $command);
        $this->services->get('btipay.capture.service')->execute(['order' => new \Order(7)], 'btipay_api_payment_handle', 100);
        self::assertEquals(100, \OrderPayment::$paid);
        self::assertSame([2], \Order::$history);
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

    public function testBusyReturnShowsPendingWithoutAnErrorOrPaymentRetry(): void
    {
        require_once __DIR__ . '/../../controllers/front/return.php';
        $controller = new \BtipayReturnModuleFrontController();
        $controller->services = $this->services;
        $controller->module = (object) ['active' => true, 'name' => 'btipay'];
        $controller->context = (object) ['customer' => (object) ['id' => 1], 'smarty' => $controller, 'link' => $controller];
        $command = $this->createMock(CommandInterface::class);
        $command->expects(self::once())->method('execute')->willReturnCallback(function ($subject) {
            $this->services->get('btipay.payment_details.handler')->handle($subject, $this->response('DEPOSITED', 10000));
        });
        $this->services->set('btipay.payment_details.command', $command);
        \Db::$timeouts = 2;
        $controller->postProcess();

        self::assertSame('module:btipay/views/templates/front/pending.tpl', $controller->template);
        self::assertArrayNotHasKey('errors', $controller->assigned);
        self::assertArrayNotHasKey('payment_link', $controller->assigned);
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
            self::assertFalse(OrderLock::isHeld(7));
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

    private function depositWebhook(string $id = 'card'): void
    {
        $this->services->get('btipay.webhook.service')->executeWebhook((object) [
            'operation' => 'deposited', 'status' => 1, 'mdOrder' => $id,
        ]);
    }

    private function splitDetails(string $status, int $pointsAmount): array
    {
        $cardAmount = 10000 - $pointsAmount;
        $card = $this->response($status, $status === 'DEPOSITED' ? $cardAmount : 0);
        $card->fromArray([
            'amount' => $cardAmount,
            'attributes' => [(object) ['name' => 'loyalties', 'value' => 'LOY:points']],
        ] + $card->toArray());
        $points = $this->response($status, $status === 'DEPOSITED' ? $pointsAmount : 0);
        $points->fromArray(['currency' => 777, 'amount' => $pointsAmount] + $points->toArray());
        $card->paymentAmountInfo->approvedAmount = $cardAmount;
        $points->paymentAmountInfo->approvedAmount = $pointsAmount;

        return [$card, $points];
    }

    public function testDepositBeforeReturnIncludesLoyaltyWithoutPriorApproval(): void
    {
        \Order::$state = 14;
        \Db::$payments['card']['status'] = 'PENDING';
        [$card, $points] = $this->splitDetails('DEPOSITED', 2000);
        $this->client->method('getPaymentDetails')->willReturnCallback(function ($request) use ($card, $points) {
            self::assertFalse(\Db::$locked);

            return $request['orderId'] === 'card' ? $card : $points;
        });

        $this->depositWebhook();
        self::assertEquals(100, \OrderPayment::$paid);
        self::assertEquals(20, \Db::$payments['points']['capture_amount']);
        self::assertSame([2], \Order::$history);

        $this->services->get('btipay.payment_details.handler')->handle(['ipayId' => 'card', 'saveCard' => false], $card);
        $this->depositWebhook();
        self::assertSame([2], \Order::$history);
        self::assertEquals(100, \OrderPayment::$paid);
    }

    /** @dataProvider loyaltyCaptureCases */
    public function testCaptureWithLoyalty(bool $webhookOnly, int $amount, int $expectedState): void
    {
        \Db::$payments['card']['amount'] = 60;
        \Db::$payments['points'] = [
            'id' => 2, 'order_id' => 7, 'ipay_id' => 'points', 'currency' => 'LOY',
            'status' => 'APPROVED', 'amount' => 40, 'capture_amount' => 0,
        ];
        [$card, $points] = $this->splitDetails('APPROVED', 4000);
        [$cardDeposit, $pointsDeposit] = $this->splitDetails('DEPOSITED', 4000);
        if ($webhookOnly) {
            $this->client->method('getPaymentDetails')->willReturn($pointsDeposit);
        } else {
            $this->client->method('getPaymentDetails')->willReturnOnConsecutiveCalls($card, $points, $pointsDeposit);
            $command = $this->createMock(CommandInterface::class);
            $command->method('execute')->willReturnOnConsecutiveCalls($pointsDeposit, $cardDeposit);
            $this->services->set('btipay.capture.command', $command);
            $this->services->get('btipay.capture.service')->execute(['order' => new \Order(7)], 'btipay_api_payment_handle', $amount);
            self::assertEquals($amount, \OrderPayment::$paid);
            self::assertSame([$expectedState], \Order::$history);
        }

        $this->depositWebhook('points');
        self::assertEquals($amount, \OrderPayment::$paid);
        self::assertSame([$expectedState], \Order::$history);
        self::assertSame($amount === 40 ? 'APPROVED' : 'DEPOSITED', \Db::$payments['card']['status']);
    }

    public function loyaltyCaptureCases(): array
    {
        return [
            'loyalty webhook without admin' => [true, 40, 17],
            'only loyalty captured by admin' => [false, 40, 17],
            'admin captures both legs' => [false, 100, 2],
        ];
    }

    public function testIncreasingDepositsUpdateAmountAndAdvancePartialInvoiceOnlyOnce(): void
    {
        $this->client->method('getPaymentDetails')->willReturnOnConsecutiveCalls(
            $this->response('DEPOSITED', 4000), $this->response('DEPOSITED', 8000),
            $this->response('DEPOSITED', 4000), $this->response('DEPOSITED', 10000),
            $this->response('DEPOSITED', 10000)
        );
        foreach ([40, 80, 80, 100, 100] as $expected) {
            $this->depositWebhook();
            self::assertEquals($expected, \OrderPayment::$paid);
            self::assertEquals($expected, \Db::$payments['card']['capture_amount']);
        }

        self::assertSame([17, 2], \Order::$history);
    }

    public function testFullReturnAdvancesInvoicedPartialAndKeepsLoyaltyOnReplay(): void
    {
        \Order::$state = 17;
        \Db::$payments['card']['status'] = 'DEPOSITED';
        \Db::$payments['card']['capture_amount'] = 40;
        [$card, $points] = $this->splitDetails('DEPOSITED', 2000);
        $this->client->method('getPaymentDetails')->willReturn($points);
        $handler = $this->services->get('btipay.payment_details.handler');
        $subject = ['ipayId' => 'card', 'saveCard' => false];
        $handler->handle($subject, $card);
        self::assertSame([2], \Order::$history);
        $handler->handle($subject, $this->response('DEPOSITED', 8000));
        self::assertEquals(100, \OrderPayment::$paid);
        self::assertSame([2], \Order::$history);
    }

    /** @dataProvider backorderCallbackCases */
    public function testBackorderCallbacks(int $initial, string $status, int $amount, array $history): void
    {
        \Order::$state = $initial;
        \Db::$payments['card']['status'] = 'PENDING';
        $details = $this->response($status, $amount * 100);
        $this->client->method('getPaymentDetails')->willReturn($details);
        $webhook = (object) ['operation' => strtolower($status), 'status' => 1, 'mdOrder' => 'card'];

        $this->services->get('btipay.webhook.service')->executeWebhook($webhook);
        self::assertSame($history, \Order::$history);
        self::assertEquals($amount, \OrderPayment::$paid);
        $this->services->get('btipay.payment_details.handler')->handle(['ipayId' => 'card', 'saveCard' => false], $details);
        self::assertSame($history, \Order::$history);
        self::assertEquals($amount, \OrderPayment::$paid);
    }

    public function backorderCallbackCases(): array
    {
        return [
            'unpaid backorder approved' => [42, 'APPROVED', 0, [15]],
            'unpaid backorder partially captured' => [42, 'DEPOSITED', 40, [17]],
            'unpaid backorder fully captured' => [42, 'DEPOSITED', 100, [2]],
            'paid backorder stays paid' => [43, 'DEPOSITED', 100, []],
            'merchant status survives approval' => [55, 'APPROVED', 0, []],
            'merchant status survives capture' => [55, 'DEPOSITED', 100, []],
        ];
    }

    public function testReturnBeforeWebhookCompletesUnpaidBackorderOnce(): void
    {
        \Order::$state = 42;
        \Db::$payments['card']['status'] = 'PENDING';
        $deposit = $this->response('DEPOSITED', 10000);
        $this->client->method('getPaymentDetails')->willReturn($deposit);
        $this->services->get('btipay.payment_details.handler')->handle(['ipayId' => 'card', 'saveCard' => false], $deposit);
        self::assertSame([2], \Order::$history);
        $this->depositWebhook();
        self::assertSame([2], \Order::$history);
        self::assertEquals(100, \OrderPayment::$paid);
    }

    /** @dataProvider backorderAdminCases */
    public function testAdminCaptureRespectsOrderState(int $initial, int $amount, array $history): void
    {
        \Order::$state = $initial;
        $this->client->method('getPaymentDetails')->willReturn($this->response('APPROVED'));
        $command = $this->createMock(CommandInterface::class);
        $command->expects(self::once())->method('execute')->willReturn($this->response('DEPOSITED', $amount * 100));
        $this->services->set('btipay.capture.command', $command);
        $this->services->get('btipay.capture.service')->execute(['order' => new \Order(7)], 'btipay_api_payment_handle', $amount);

        self::assertEquals($amount, \OrderPayment::$paid);
        self::assertSame($history, \Order::$history);
    }

    public function backorderAdminCases(): array
    {
        return [
            'unpaid backorder partial capture' => [42, 40, [17]],
            'unpaid backorder full capture' => [42, 100, [2]],
            'merchant status survives capture' => [55, 100, []],
        ];
    }

    public function testDepositDoesNotReopenShippedOrder(): void
    {
        \Order::$state = 4;
        $deposit = $this->response('DEPOSITED', 10000);
        $this->client->method('getPaymentDetails')->willReturn($deposit);
        $this->depositWebhook();
        $this->services->get('btipay.payment_details.handler')->handle(['ipayId' => 'card', 'saveCard' => false], $deposit);
        self::assertSame([], \Order::$history);
    }

    public function testRefundWebhookDoesNotTriggerAnotherRefundButMerchantChangesStillDo(): void
    {
        require_once __DIR__ . '/../../btipay.php';
        $module = (new \ReflectionClass(\Btipay::class))->newInstanceWithoutConstructor();
        $module->services = $this->services;
        \Order::$onStatusUpdate = [$module, 'hookActionOrderStatusUpdate'];
        \Configuration::$values['PS_OS_REFUND'] = 7;
        \Configuration::$values['BTIPAY_REFUND_ON_STATUS_CHANGE'] = 1;
        \Order::$state = 2;
        \OrderPayment::$paid = 100;
        \Db::$payments['card']['status'] = 'DEPOSITED';
        \Db::$payments['card']['capture_amount'] = 100;
        $details = $this->response('REFUNDED');
        $details->paymentAmountInfo->refundedAmount = 10000;
        $this->client->expects(self::once())->method('getPaymentDetails')->willReturnCallback(function () use ($details) {
            self::assertFalse(\Db::$locked);

            return $details;
        });
        $refund = $this->createMock(\BTiPay\Service\RefundService::class);
        $refundCalls = [];
        $refund->method('customRefund')->willReturnCallback(function () use (&$refundCalls) {
            $refundCalls[] = \Db::$locked;
        });
        $this->services->set('btipay.refund.service', $refund);
        $this->services->get('btipay.webhook.service')->executeWebhook((object) [
            'operation' => 'refunded', 'status' => 1, 'mdOrder' => 'card',
        ]);
        self::assertSame([7], \Order::$history);
        self::assertSame([], $refundCalls);
        self::assertSame([['history', true], ['email', false]], \OrderHistory::$events);
        $module->hookActionOrderStatusUpdate(['id_order' => 7, 'newOrderStatus' => (object) ['id' => 7]]);
        self::assertSame([false], $refundCalls);
    }

    public function testWebhookLockExceptionRequestsRetryWithoutUpdatingPayment(): void
    {
        $error = new \RuntimeException('GET_LOCK failed');
        \Db::$beforeLock = function () use ($error) {
            throw $error;
        };
        $this->client->method('getPaymentDetails')->willReturn($this->response('DEPOSITED', 10000));
        try {
            $this->depositWebhook();
            self::fail('Expected a retryable lock failure.');
        } catch (CouldNotHandleLocking $e) {
            self::assertSame($error, $e->getPrevious());
            self::assertSame('APPROVED', \Db::$payments['card']['status']);
            self::assertSame(0, \OrderPayment::$paid);
            self::assertSame([], \Order::$history);
        }
    }

    public function testSecondAdminCaptureUsesBankTotalBeforeTheCommand(): void
    {
        \Order::$state = 17;
        \OrderPayment::$paid = 40;
        \Db::$payments['card']['capture_amount'] = 40;
        \Db::$payments['card']['status'] = 'DEPOSITED';
        $before = $this->response('DEPOSITED', 4000);
        $before->paymentAmountInfo->approvedAmount = 6000;
        $this->client->method('getPaymentDetails')->willReturn($before);
        $command = $this->createMock(CommandInterface::class);
        $command->expects(self::once())->method('execute')->willReturn($this->response('DEPOSITED', 10000));
        $this->services->set('btipay.capture.command', $command);

        $this->services->get('btipay.capture.service')->execute(['order' => new \Order(7)], 'btipay_api_payment_handle', 60);
        self::assertEquals(100, \OrderPayment::$paid);
        self::assertSame([2], \Order::$history);
    }

    public function testLoyaltyPaymentSurvivesCardCommandFailure(): void
    {
        \Db::$payments['card']['amount'] = 60;
        \Db::$payments['points'] = [
            'id' => 2, 'order_id' => 7, 'ipay_id' => 'points', 'currency' => 'LOY',
            'status' => 'APPROVED', 'amount' => 40, 'capture_amount' => 0,
        ];
        [$card, $points] = $this->splitDetails('APPROVED', 4000);
        $this->client->method('getPaymentDetails')->willReturnOnConsecutiveCalls($card, $points);
        $command = $this->createMock(CommandInterface::class);
        $command->expects(self::exactly(2))->method('execute')->willReturnCallback(function ($request) {
            if ($request['ipayId'] === 'card') {
                throw new \RuntimeException('Card command failed');
            }

            return $this->response('DEPOSITED', 4000);
        });
        $this->services->set('btipay.capture.command', $command);

        try {
            $this->services->get('btipay.capture.service')->execute(['order' => new \Order(7)], 'btipay_api_payment_handle', 100);
            self::fail('Expected the card error to reach the merchant.');
        } catch (\RuntimeException $error) {
            self::assertSame('Card command failed', $error->getMessage());
        }
        self::assertEquals(40, \OrderPayment::$paid);
        self::assertSame([17], \Order::$history);
    }

    public function testFullReturnUsesNewerLoyaltyDepositWhenFetchedDetailsAreStale(): void
    {
        \Order::$state = 17;
        \OrderPayment::$paid = 20;
        \Db::$payments['points'] = [
            'id' => 2, 'order_id' => 7, 'ipay_id' => 'points', 'parent_ipay_id' => 'card',
            'currency' => 'LOY', 'status' => 'DEPOSITED', 'amount' => 20, 'capture_amount' => 20,
        ];
        [$card] = $this->splitDetails('DEPOSITED', 2000);
        [, $stalePoints] = $this->splitDetails('APPROVED', 2000);
        $this->client->method('getPaymentDetails')->willReturn($stalePoints);
        $this->services->get('btipay.payment_details.handler')->handle(['ipayId' => 'card', 'saveCard' => false], $card);

        self::assertEquals(100, \OrderPayment::$paid);
        self::assertSame([2], \Order::$history);
        self::assertEquals(20, \Db::$payments['points']['capture_amount']);
    }

    public function testReturnRecordsLoyaltyCaptureWhenCardRemainsApproved(): void
    {
        \Configuration::$values['BTIPAY_APPROVED_ORDER_STATUS'] = 2;
        \Order::$state = 2;
        [$card] = $this->splitDetails('APPROVED', 4000);
        [, $points] = $this->splitDetails('DEPOSITED', 4000);
        $this->client->method('getPaymentDetails')->willReturn($points);

        $this->services->get('btipay.payment_details.handler')->handle(['ipayId' => 'card', 'saveCard' => false], $card);
        self::assertSame([17], \Order::$history);
        self::assertEquals(40, \OrderPayment::$paid);
        self::assertSame('APPROVED', \Db::$payments['card']['status']);
    }

    public function testRetryDoesNotIncludeLoyaltyFromThePreviousCardPayment(): void
    {
        \Db::$payments['points'] = [
            'id' => 2, 'order_id' => 7, 'ipay_id' => 'points', 'parent_ipay_id' => 'old-card',
            'currency' => 'LOY', 'status' => 'DEPOSITED', 'amount' => 20, 'capture_amount' => 20,
        ];
        $card = $this->response('DEPOSITED', 8000);
        $this->client->method('getPaymentDetails')->willReturn($card);
        $this->depositWebhook();
        self::assertEquals(80, \OrderPayment::$paid);
        $this->services->get('btipay.payment_details.handler')->handle(['ipayId' => 'card', 'saveCard' => false], $card);
        self::assertEquals(80, \OrderPayment::$paid);
        self::assertSame([17], \Order::$history);
    }
}
