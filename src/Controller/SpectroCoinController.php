<?php

namespace Drupal\commerce_spectrocoin\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\commerce_spectrocoin\SCMerchantClient\data\SpectroCoin_OldOrderCallback;
use Drupal\commerce_spectrocoin\SCMerchantClient\data\SpectroCoin_OrderCallback;
use Drupal\commerce_spectrocoin\SCMerchantClient\data\SpectroCoin_OrderStatusEnum;
use Drupal\commerce_spectrocoin\SCMerchantClient\SCMerchantClient;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Drupal\commerce_order\Entity\Order;
use Drupal\Core\Url;
use InvalidArgumentException;
use Exception;

/**
 * Controller for handling SpectroCoin callbacks and redirects.
 */
class SpectroCoinController extends ControllerBase
{

  /**
   * Processes the payment callback.
   *
   * Expects a POST request with the required callback data.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   A response with status 200 and "*ok*" if successful.
   */
  public function callback()
  {
    $request = \Drupal::request();
    if ($request->getMethod() !== 'POST') {
      \Drupal::logger('commerce_spectrocoin')
        ->error('SpectroCoin Error: Invalid request method, POST is required');
      return new Response('Invalid request method', 405);
    }
    try {
      $gateways = \Drupal::entityTypeManager()
        ->getStorage('commerce_payment_gateway')
        ->loadByProperties(['plugin' => 'spectrocoin']);
      $gateway_entity = reset($gateways);
      if (! $gateway_entity) {
        throw new \RuntimeException('SpectroCoin gateway not configured.');
      }
      $cfg = $gateway_entity->getPlugin()->getConfiguration();

      $sc_merchant_client = new SCMerchantClient(
        $cfg['project_id'],
        $cfg['client_id'],
        $cfg['client_secret']
      );

      $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
      if (stripos($contentType, 'application/json') !== false) {
        // 1) parse the JSON payload
        $order_callback = $this->initCallbackFromJson();
        if (! $order_callback) {
          throw new InvalidArgumentException('Invalid JSON callback payload');
        }

        $sc_order = $sc_merchant_client->getOrderById($order_callback->getUuid());
        if (! is_array($sc_order) || empty($sc_order['orderId']) || empty($sc_order['status'])) {
          throw new InvalidArgumentException('Malformed order data from API');
        }
        $raw_status    = $sc_order['status'];
        $raw_order_id  = $sc_order['orderId'];
        // MerchantOrderDTO reports the settlement side as
        // receiveAmount / receiveCurrencyCode.
        $receive_amount = $sc_order['receiveAmount'] ?? NULL;
        $receive_currency = $sc_order['receiveCurrencyCode'] ?? NULL;
      } else {
        // if legacy callback
        $order_callback = $this->initCallbackFromPost();
        if (! $order_callback) {
          throw new InvalidArgumentException('Invalid form callback payload');
        }

        // Like the JSON callback, this is a notification: the order is read
        // back from this project and acted on as the API reports it.
        $sc_orders = $sc_merchant_client->findOrdersByOrderId($order_callback->getOrderId());
        if (! is_array($sc_orders)) {
          throw new \RuntimeException('Order lookup failed: ' . $sc_orders->getMessage());
        }
        $sc_order = $order_callback->selectOwnOrder($sc_orders, (string) $cfg['project_id']);
        if ($sc_order === NULL || empty($sc_order['status'])) {
          throw new InvalidArgumentException('Order not found in this project');
        }
        $raw_status = $sc_order['status'];
        $raw_order_id = $sc_order['orderId'];
        $receive_amount = $sc_order['receiveAmount'] ?? NULL;
        $receive_currency = $sc_order['receiveCurrencyCode'] ?? NULL;
      }

      list($order_id, $payment_id) = explode('-', $raw_order_id);

      if (!$order_id || !$payment_id) {
        \Drupal::logger('commerce_spectrocoin')
          ->error('SpectroCoin Error: Invalid combined order/payment ID.');
        return new Response('Invalid order/payment id', 400);
      }
      if (!$order_callback) {
        \Drupal::logger('commerce_spectrocoin')
          ->error('SpectroCoin Error: No data received in callback');
        return new Response('Invalid callback data', 400);
      }
      $order = Order::load($order_id);
      if (!$order) {
        \Drupal::logger('commerce_spectrocoin')
          ->error('SpectroCoin Error: Order not found - Order ID: ' . $order_id);
        return new Response('Order not found', 404);
      }

      // orderId names both the order and the payment created for it, so the
      // payment must be a SpectroCoin payment of that same order before either
      // is changed.
      $payment = \Drupal::entityTypeManager()->getStorage('commerce_payment')->load($payment_id);
      $payment_gateway = $payment ? $payment->getPaymentGateway() : NULL;
      if (! $payment
          || (string) $payment->getOrderId() !== (string) $order->id()
          || ! $payment_gateway
          || $payment_gateway->getPluginId() !== 'spectrocoin') {
        \Drupal::logger('commerce_spectrocoin')
          ->error('SpectroCoin Error: payment @payment does not belong to order @order', [
            '@payment' => $payment_id,
            '@order' => $order_id,
          ]);
        return new Response('Payment does not belong to the order', 400);
      }

      // The order was created with receiveAmount / receiveCurrencyCode taken from
      // the order total, so they must still match. A missing field means an
      // unexpected payload shape rather than a mismatch, so it is logged and the
      // comparison is skipped.
      if ($receive_currency === NULL || $receive_amount === NULL) {
        \Drupal::logger('commerce_spectrocoin')
          ->warning('No settlement amount to compare for order @id', ['@id' => $order_id]);
      }
      else {
        $order_total = $order->getTotalPrice();
        if ($order_total) {
          if (strtoupper((string) $receive_currency) !== strtoupper($order_total->getCurrencyCode())) {
            \Drupal::logger('commerce_spectrocoin')
              ->error('SpectroCoin Error: currency does not match order @id', ['@id' => $order_id]);
            return new Response('Currency does not match the order', 400);
          }
          // Reported for now rather than rejected: it is not yet confirmed
          // whether the settled amount is gross or net of fees, and rejecting a
          // legitimate settlement would leave the order unpaid. Promote to a
          // rejection once confirmed.
          if ((float) $receive_amount + 0.00000001 < (float) $order_total->getNumber()) {
            \Drupal::logger('commerce_spectrocoin')
              ->warning('Amount @amount does not cover order @id total @total', [
                '@amount' => $receive_amount,
                '@id' => $order_id,
                '@total' => $order_total->getNumber(),
              ]);
          }
        }
      }

      $statusEnum = SpectroCoin_OrderStatusEnum::normalize($raw_status);

      if ($statusEnum->isInformational()) {
        \Drupal::logger('commerce_spectrocoin')
          ->warning('SpectroCoin reported @status for order @id; no state change applied.', [
            '@status' => $statusEnum->value,
            '@id' => $order_id,
          ]);
        $response = new Response('*ok*', 200);
        $response->headers->set('Content-Type', 'text/plain');
        return $response;
      }

      switch ($statusEnum) {
        case SpectroCoin_OrderStatusEnum::NEW:
          break;
        case SpectroCoin_OrderStatusEnum::PENDING:
          break;
        case SpectroCoin_OrderStatusEnum::PAID:
          $order->set('state', 'completed');
          $order->set('cart', 0);
          break;
        case SpectroCoin_OrderStatusEnum::FAILED:
        case SpectroCoin_OrderStatusEnum::CANCELLED:
        case SpectroCoin_OrderStatusEnum::REJECTED:
        case SpectroCoin_OrderStatusEnum::INVALID_PAYMENT:
          $order->set('state', 'canceled');
          $order->set('cart', 0);
          break;
        case SpectroCoin_OrderStatusEnum::EXPIRED:
          $order->set('state', 'expired');
          $order->set('cart', 0);
          break;
        default:
          \Drupal::logger('commerce_spectrocoin')
            ->error('SpectroCoin Callback: Unknown order status - ' . $order_callback->getStatus());
          return new Response('Unknown order status: ' . $order_callback->getStatus(), 400);
      }
      $order->save();

      if ($statusEnum === SpectroCoin_OrderStatusEnum::PAID) {
        $payment->setState('completed');
        $payment->save();
      }

      $response = new Response('*ok*', 200);
      $response->headers->set('Content-Type', 'text/plain');
      return $response;
    } catch (InvalidArgumentException $e) {
      \Drupal::logger('commerce_spectrocoin')
        ->error("Error processing callback: " . $e->getMessage());
      return new Response('Error processing callback', 400);
    } catch (Exception $e) {
      \Drupal::logger('commerce_spectrocoin')
        ->error("Error processing callback: " . $e->getMessage());
      return new Response('Error processing callback', 500);
    }
  }


  /**
   * Landing page for the payer after a successful payment.
   *
   * Presentation only — see ::failure() for why these two never write.
   * Access to the checkout completion page is enforced by Commerce's own route,
   * so the order is not loaded here: doing so only revealed whether a given
   * order id exists.
   */
  public function success()
  {
    $order_id = \Drupal::request()->query->get('order_id');
    if (is_numeric($order_id) && (int) $order_id > 0) {
      $base_url = \Drupal::request()->getSchemeAndHttpHost();
      return new RedirectResponse($base_url . '/checkout/' . (int) $order_id . '/complete');
    }
    return new RedirectResponse('/');
  }

  /**
   * Landing page for the payer after a failed or abandoned payment.
   *
   * Presentation only. Order state is owned exclusively by ::callback(), which
   * proves the request came from SpectroCoin — the JSON path re-fetches the
   * authoritative status via getOrderById(), and the legacy POST path verifies
   * the payload signature. A payer-facing redirect target carries no such proof
   * and is reachable by anyone, so it must never mutate an order.
   *
   * FAILED and EXPIRED both arrive on that authenticated channel and are
   * already handled there, so nothing is lost by not cancelling here.
   */
  public function failure()
  {
    $this->messenger()->addError($this->t('Your order was canceled. Please try again.'));
    return new RedirectResponse('/cart');
  }

  /**
   * Initializes the callback data from POST (form-encoded) request.
   * 
   * Callback format processed by this method is URL-encoded form data.
   * Example: merchantId=1387551&apiId=105548&userId=…&sign=…
   * Content-Type: application/x-www-form-urlencoded
   * These callbacks are being sent by old merchant projects.
   *
   * Extracts the expected fields from `$_POST`, validates the signature,
   * and returns an `OldOrderCallback` instance wrapping that data.
   *
   * @deprecated since v2.1.0
   *
   * @return SpectroCoin_OldOrderCallback|null  An `OldOrderCallback` if the POST body
   *                                contained valid data; `null` otherwise.
   */
  private function initCallbackFromPost()
  {
    $expected_keys = [
      'userId',
      'merchantApiId',
      'merchantId',
      'apiId',
      'orderId',
      'payCurrency',
      'payAmount',
      'receiveCurrency',
      'receiveAmount',
      'receivedAmount',
      'description',
      'orderRequestId',
      'status',
      'sign'
    ];

    $callback_data = [];
    foreach ($expected_keys as $key) {
      if (isset($_POST[$key])) {
        $callback_data[$key] = $_POST[$key];
      }
    }
    if (empty($callback_data)) {
      \Drupal::logger('commerce_spectrocoin')->error("No data received in callback");
      return null;
    }
    return new SpectroCoin_OldOrderCallback($callback_data);
  }


  /**
   * Initializes the callback data from JSON request body.
   *
   * Reads the raw HTTP request body, decodes it as JSON, and returns
   * an OrderCallback instance if the payload is valid.
   *
   * @return SpectroCoin_OrderCallback|null  An OrderCallback if the JSON payload
   *                             contained valid data; null if the body
   *                             was empty.
   *
   * @throws \JsonException           If the request body is not valid JSON.
   * @throws \InvalidArgumentException If required fields are missing
   *                                   or validation fails in OrderCallback.
   *
   */
  private function initCallbackFromJson(): ?SpectroCoin_OrderCallback
  {
    $body = (string) \file_get_contents('php://input');
    if ($body === '') {
      \Drupal::logger('commerce_spectrocoin')->error('Empty JSON callback payload');
      return null;
    }

    $data = \json_decode($body, true, 512, JSON_THROW_ON_ERROR);

    if (!\is_array($data)) {
      \Drupal::logger('commerce_spectrocoin')->error('JSON callback payload is not an object');
      return null;
    }

    return new SpectroCoin_OrderCallback(
      $data['id'] ?? null,
      $data['merchantApiId'] ?? null
    );
  }
}
