<?php
namespace Payments;

/** A payment provider. MockGateway is the demo implementation; a JazzCash sandbox gateway will implement this too. */
interface Gateway {
    public function name(): string;

    /** Returns the URL to send the player to so they can pay. */
    public function start(array $payment, array $booking): string;

    /**
     * Authenticates a gateway callback.
     * @return array{ref:string,success:bool}
     * @throws \ApiError on a bad signature or malformed request
     */
    public function verify(array $request): array;

    /** Returns true when the refund was accepted by the provider. */
    public function refund(array $payment, int $amountRs): bool;
}
