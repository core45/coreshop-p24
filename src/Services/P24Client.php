<?php

declare(strict_types=1);

namespace Core45\P24\Services;

use Illuminate\Support\Facades\Log;

class P24Client
{
    private $crc;

    private $key;

    private $merchantId;

    private $posId;

    private $country;

    private $currency;

    private $urlReturn;

    private $urlStatus;

    private $p24_api_url;

    private $p24_transaction_panel_url;

    private $sessionId;

    private $amount;

    private $clientEmail;

    private $clientName;

    private $description = '';

    public function __construct()
    {
        $this->crc = config('p24.crc');
        $this->key = config('p24.key');
        $this->merchantId = (int) config('p24.merchantId');
        $this->posId = config('p24.posId');
        $this->country = config('p24.country');
        $this->currency = config('p24.currency');
        $this->urlReturn = url('').config('p24.url_return');
        $this->urlStatus = url('').config('p24.url_status');
        $this->p24_api_url = config('p24.production') ? 'https://secure.przelewy24.pl/api/v1' : 'https://sandbox.przelewy24.pl/api/v1';
        $this->p24_transaction_panel_url = config('p24.production') ? 'https://secure.przelewy24.pl/trnRequest/' : 'https://sandbox.przelewy24.pl/trnRequest/';

        if (!$this->crc or !$this->key or !$this->merchantId or !$this->posId) {
            Log::error('P24 configuration error.');
            throw new \Exception('Missing P24 configuration.');
        }
    }

    public function setSessionId(string $sessionId)
    {
        $this->sessionId = $sessionId;

        return $this;
    }

    public function setAmount(int $amount)
    {
        $this->amount = $amount;

        return $this;
    }

    public function setClientEmail(string $email)
    {
        $this->clientEmail = $email;

        return $this;
    }

    public function setClientName(string $name)
    {
        $this->clientName = $name;

        return $this;
    }

    public function setDescription(string $description)
    {
        $this->description = $description;

        return $this;
    }

    /**
     * Override the configured browser return URL for this transaction, e.g. to append an
     * OrderReturnReference so the customer's browser can be routed back to the right order
     * even if their session was lost.
     */
    public function setUrlReturn(string $urlReturn): self
    {
        $this->urlReturn = $urlReturn;

        return $this;
    }

    public function getP24TransactionPanelUrl(string $token)
    {
        return $this->p24_transaction_panel_url.$token;
    }

    public function getSessionId()
    {
        return $this->sessionId;
    }

    public function registerTransaction()
    {
        if (!isset($this->sessionId) or !isset($this->amount) or !isset($this->clientEmail) or !isset($this->clientName)) {
            throw new \InvalidArgumentException('Missing one of the parameters.');
        }
        $data = [
            'merchantId' => $this->merchantId,
            'posId' => $this->posId,
            'sign' => $this->sign(),
            'amount' => $this->amount,
            'currency' => $this->currency,
            'description' => $this->description,
            'email' => $this->clientEmail,
            'country' => $this->country,
            'urlReturn' => $this->urlReturn,
            'urlStatus' => $this->urlStatus,
            'sessionId' => $this->sessionId,
            'method' => 0,
            'client' => $this->clientName,
            'language' => $this->country,
        ];

        return $this->send($data, '/transaction/register', 'POST');
    }

    public function confirmTransaction(string $p24OrderId)
    {
        $data = [
            'merchantId' => $this->merchantId,
            'posId' => $this->posId,
            'sessionId' => $this->sessionId,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'orderId' => $p24OrderId,
            'sign' => $this->sign($p24OrderId),
        ];

        return $this->send($data, '/transaction/verify', 'PUT');
    }

    private function send(array $data, string $uri, string $method)
    {
        $ch = curl_init($this->p24_api_url.$uri);

        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_USERPWD, $this->merchantId.':'.$this->key);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

        $error = curl_error($ch);
        if ($error) {
            Log::error('P24 curl error: '.$error);
        }

        $response = curl_exec($ch);

        $result = json_decode($response);

        if (isset($result->error)) {
            Log::error('P24 error: '.$result->error.', '.$result->code);
        }

        return $result;
    }

    /**
     * Sign the communication with Przelewy24
     * If $p24OrderId is NOT present we're assuming that we are signing the register payment part of the communication process.
     * If $p24OrderId is present we are signing the verification.
     *
     * @param  string|null  $p24OrderId
     */
    private function sign($p24OrderId = false): string
    {
        if ($p24OrderId) {
            $data = [
                'sessionId' => $this->sessionId,
                'orderId' => (int) $p24OrderId,
                'amount' => $this->amount,
                'currency' => $this->currency,
                'crc' => $this->crc,
            ];
        } else {
            $data = [
                'sessionId' => $this->sessionId,
                'merchantId' => $this->merchantId,
                'amount' => $this->amount,
                'currency' => $this->currency,
                'crc' => $this->crc,
            ];
        }

        $string = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash('sha384', $string);
    }
}
