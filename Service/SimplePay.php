<?php

namespace Padam87\SimplePayBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Padam87\SimplePayBundle\Entity\Item;
use Padam87\SimplePayBundle\Entity\Transaction;
use Padam87\SimplePayBundle\Exception\ErrorCodeException;
use Padam87\SimplePayBundle\Exception\InvalidSignatureException;
use Padam87\SimplePayBundle\Exception\UnknownTransactionException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class SimplePay
{
    public function __construct(
        private HttpClientInterface $client,
        private ConfigHelper $configHelper,
        private UrlGeneratorInterface $router,
        private ValidatorInterface $validator,
        private RequestStack $requestStack,
        private EntityManagerInterface $em
    ) {
    }

    public function start(Transaction $transaction, ?string $cardSecret = null): array
    {
        $violations = $this->validator->validate($transaction);

        if ($violations->count() > 0) {
            throw new \Exception('Transaction must be valid');
        }

        $merchant = $this->configHelper->getMerchant($transaction->getCurrency());

        $transaction->setMerchant($merchant['id']);

        $data = $this->transactionToArray($transaction, $cardSecret);
        $data['url'] = $this->router->generate(
            $this->configHelper->get('backref_route'),
            $this->getRouteParameters($transaction, $this->configHelper->get('backref_route_parameters')),
            UrlGeneratorInterface::ABSOLUTE_URL
        );

        if ($transaction->getRecurring() !== null) {
            $data['recurring'] = $transaction->getRecurring()->toArray();
        }

        $response = $this->post($this->configHelper->getStartUrl(), $merchant['secret'], $data);

        $this->handleResponse($response, $transaction);

        return $response->toArray();
    }

    public function callDo(Transaction $transaction, ?string $cardSecret = null): array
    {
        $violations = $this->validator->validate($transaction);

        if ($violations->count() > 0) {
            throw new \Exception('Transaction must be valid');
        }

        $merchant = $this->configHelper->getMerchant($transaction->getCurrency());

        $transaction->setMerchant($merchant['id']);

        $data = $this->transactionToArray($transaction, $cardSecret);
        $data['cardId'] = $transaction->getCardId();
        $data['type'] = 'CIT';

        if ($transaction->getBrowser() !== null) {
            $data['browser'] = $transaction->getBrowser()->toArray();
        }

        $response = $this->post($this->configHelper->getDoUrl(), $merchant['secret'], $data);

        $this->handleResponse($response, $transaction);

        return $response->toArray();
    }

    public function doRecurring(Transaction $transaction): array
    {
        $violations = $this->validator->validate($transaction);

        if ($violations->count() > 0) {
            throw new \Exception('Transaction must be valid');
        }

        $merchant = $this->configHelper->getMerchant($transaction->getCurrency());

        $transaction->setMerchant($merchant['id']);

        $data = $this->transactionToArray($transaction);
        $data['token'] = $transaction->getToken();
        $data['type'] = 'MIT';
        $data['threeDSReqAuthMethod'] = '02';

        $response = $this->post($this->configHelper->getDoRecurringUrl(), $merchant['secret'], $data);

        $this->handleResponse($response, $transaction);

        return $response->toArray();
    }

    public function tokenCancel(string $token, string $currency): array
    {
        $merchant = $this->configHelper->getMerchant($currency);

        $data = [
            'token' => $token,
            'merchant' => $merchant['id'],
            'salt' => bin2hex(openssl_random_pseudo_bytes(16)),
            'sdkVersion' => '@Padam87\SimplePayBundle',
        ];

        $response = $this->post($this->configHelper->getTokenCancelUrl(), $merchant['secret'], $data);

        return $response->toArray();
    }

    public function cardCancel(string $cardId, string $currency): array
    {
        $merchant = $this->configHelper->getMerchant($currency);

        $data = [
            'cardId' => $cardId,
            'merchant' => $merchant['id'],
            'salt' => bin2hex(openssl_random_pseudo_bytes(16)),
            'sdkVersion' => '@Padam87\SimplePayBundle',
        ];

        $response = $this->post($this->configHelper->getCardCancelUrl(), $merchant['secret'], $data);

        return $response->toArray();
    }

    private function transactionToArray(Transaction $transaction, ?string $cardSecret = null): array
    {
        $data = [
            'salt' => $transaction->getSalt(),
            'merchant' => $transaction->getMerchant(),
            'orderRef' => $transaction->getOrderRef(),
            'currency' => $transaction->getCurrency(),
            'customerEmail' => $transaction->getCustomerEmail(),
            'language' => $transaction->getLanguage(),
            'sdkVersion' => '@Padam87\SimplePayBundle',
            'methods' => $transaction->getMethods(),
            'total' => (int) $transaction->getTotal() == $transaction->getTotal() ? (int) $transaction->getTotal() : $transaction->getTotal(),
            'timeout' => @date("c", time() + $transaction->getTimeout()),
            'invoice' => $transaction->getInvoice()->toArray(),
            'delivery' => $transaction->getDelivery() !== null ? $transaction->getDelivery()->toArray() : null,
            'shippingPrice' => $transaction->getShippingPrice(),
            'discount' => $transaction->getDiscount(),
        ];

        if ($cardSecret) {
            $data['cardSecret'] = $cardSecret;
            $data['threeDSReqAuthMethod'] = '02';
        }

        $data = array_filter($data, fn($value) => $value != null);

        /** @var Item $item */
        foreach ($transaction->getItems() as $item) {
            $data['items'][] = $item->toArray();
        }

        return $data;
    }

    private function handleResponse(ResponseInterface $response, Transaction $transaction): void
    {
        $responseData = $response->toArray();

        if (array_key_exists('errorCodes', $responseData)) {
            // 3004: Redirect during 3DS challenge ... not really an error, just a case
            if (count($responseData['errorCodes']) > 1 || !in_array(3004, $responseData['errorCodes'])) {
                throw new ErrorCodeException($responseData['errorCodes']);
            }
        }

        if (null !== $old = $this->em->find($this->configHelper->getTransactionEntity(), $responseData['transactionId'])) {
            $old->setStatus(Transaction::STATUS_STARTED);
        } else {
            $transaction
                ->setId($responseData['transactionId'])
                ->setStatus(Transaction::STATUS_STARTED)
            ;

            $this->em->persist($transaction);
        }
    }

    private function getRouteParameters(Transaction $transaction, array $config): array
    {
        $accessor = PropertyAccess::createPropertyAccessor();

        $parameters = [];
        foreach ($config as $name => $path) {
            $parameters[$name] = $accessor->getValue($transaction, $path);
        }

        return $parameters;
    }

    public function backref(?Request $request = null): Transaction
    {
        if ($request === null) {
            $request = $this->requestStack->getCurrentRequest();
        }

        $json = base64_decode((string) $request->query->get('r'));
        $data = json_decode($json, true);

        $merchant = $this->configHelper->getMerchantById($data['m']);

        if (!hash_equals($this->getSignature($merchant['secret'], $json), (string) $request->query->get('s'))) {
            throw new InvalidSignatureException();
        }

        if (null === $transaction = $this->em->find($this->configHelper->getTransactionEntity(), $data['t'])) {
            throw new UnknownTransactionException($data['t']);
        }

        $transaction
            ->setResponseCode($data['r'])
            ->setStatus($data['e'])
        ;

        return $transaction;
    }

    public function ipn(?Request $request = null): Transaction
    {
        if ($request === null) {
            $request = $this->requestStack->getCurrentRequest();
        }

        $signature = (string) $request->headers->get('Signature');
        $json = $request->getContent();
        $data = $request->toArray();

        $merchant = $this->configHelper->getMerchantById($data['merchant']);

        if (!hash_equals($this->getSignature($merchant['secret'], $json), $signature)) {
            throw new InvalidSignatureException();
        }

        if (null === $transaction = $this->em->find($this->configHelper->getTransactionEntity(), $data['transactionId'])) {
            throw new UnknownTransactionException($data['transactionId']);
        }

        $transaction->setStatus($data['status']);

        return $transaction;
    }

    public function ipnResponse(?Request $request = null): Response
    {
        $data = json_decode($request->getContent(), true);
        $data['receiveDate'] = @date("c", time());

        $merchant = $this->configHelper->getMerchantById($data['merchant']);

        $json = json_encode($data);

        $response = new Response($json, 200, ['Content-Type' => 'application/json']);
        $response->headers->set('Signature', $this->getSignature($merchant['secret'], $json));

        return $response;
    }

    /**
     * The signature is over the exact JSON string sent or received, so pass that string where there is one.
     * An array is encoded with json_encode()'s defaults.
     */
    public function getSignature($secret, array|string $data): string
    {
        if (is_array($data)) {
            $data = json_encode($data, \JSON_THROW_ON_ERROR);
        }

        return base64_encode(hash_hmac('sha384', $data, trim((string) $secret), true));
    }

    /**
     * Encodes the data once, and signs and sends that same string. HttpClient's "json" option encodes with other
     * flags (JSON_HEX_*), which breaks the signature (error 5302) when a value contains & ' " < or >.
     */
    private function post(string $url, string $secret, array $data): ResponseInterface
    {
        $json = json_encode($data, \JSON_THROW_ON_ERROR);

        return $this->client->request(
            'POST',
            $url,
            [
                'body' => $json,
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Signature' => $this->getSignature($secret, $json),
                ],
                'verify_peer' => false,
            ]
        );
    }
}
