<?php
namespace Payments;

/** Fake gateway for the demo: no money moves. Callbacks are HMAC-signed so they cannot be forged by editing a URL. */
class MockGateway implements Gateway {
    public function __construct(private string $secret, private string $appUrl) {}

    public function name(): string {
        return 'mock';
    }

    public function start(array $payment, array $booking): string {
        return rtrim($this->appUrl, '/') . '/public/pay-mock.html?ref=' . rawurlencode((string)$payment['gateway_ref']);
    }

    /** Signature over ref and result. Not part of Gateway: only the mock page needs to produce one. */
    public function sign(string $ref, string $result): string {
        return hash_hmac('sha256', $ref . '|' . $result, $this->secret);
    }

    public function verify(array $request): array {
        $ref = $request['ref'] ?? null;
        $result = $request['result'] ?? null;
        $sig = $request['sig'] ?? null;
        if (!is_string($ref) || $ref === '' || !is_string($result) || !is_string($sig)) {
            throw new \ApiError('bad_request', 'ref, result and sig are required');
        }
        if (!hash_equals($this->sign($ref, $result), $sig)) {
            throw new \ApiError('bad_signature', 'Payment signature check failed', 400);
        }
        if ($result !== 'success' && $result !== 'fail') {
            throw new \ApiError('bad_request', 'result must be success or fail');
        }
        return ['ref' => $ref, 'success' => $result === 'success'];
    }

    public function refund(array $payment, int $amountRs): bool {
        return true;
    }
}
