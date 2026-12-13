<?php
class ApiError extends Exception {
    public string $errorCode;
    public int $status;
    public function __construct(string $code, string $message, int $status = 400) {
        parent::__construct($message);
        $this->errorCode = $code;
        $this->status = $status;
    }
}
