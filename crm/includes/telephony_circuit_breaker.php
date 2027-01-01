<?php
/**
 * Proars CRM - Santral bağlantı devre kesici (circuit breaker)
 *
 * AMI/ARI bağlantısı sürekli başarısız olduğunda sonsuz retry döngüsünü
 * engeller. Belirli bir eşik kadar başarısızlık ardından devre kesilir
 ve belirli bir soaking süresi sonunda tekrar deneneilir.
 *
 * Kullanım:
 *   $cb = new TelephonyCircuitBreaker('ami');
 *   if ($cb->isOpen()) { // baglanti engelleniyor
 *   $cb->recordFailure();  // başarısızlık kaydet
 *   $cb->recordSuccess();  // başarılı kayıt yap
 */
declare(strict_types=1);

final class TelephonyCircuitBreaker
{
    private string $name;
    private int $failureThreshold;
    private int $recoveryTimeout; // seconds
    private int $failureCount;
    private float $lastFailureTime;
    private float $lastSuccessTime;
    private bool $halfOpen;
    private string $state = 'closed'; // closed | open | half-open

    public function __construct(string $name, int $failureThreshold = 5, int $recoveryTimeout = 60)
    {
        $this->name = $name;
        $this->failureThreshold = $failureThreshold;
        $this->recoveryTimeout = $recoveryTimeout;
        $this->failureCount = 0;
        $this->lastSuccessTime = time();
        $this->halfOpen = false;
    }

    public function isOpen(): bool
    {
        if ($this->state === 'open') {
            $age = time() - $this->lastFailureTime;
            if ($age >= $this->recoveryTimeout) {
                $this->state = 'half-open';
                $this->failureCount = 0;
                $log = "Circuit breaker {$this->name}: recovery timeout expired, entering half-open state";
                error_log($log);
            }
            return true;
        }
        if ($this->state === 'half-open') {
            return true; // allow one attempt
        }
        return false; // closed state
    }

    public function recordFailure(): void
    {
        $this->failureCount++;
        $this->lastFailureTime = time();

        if ($this->failureCount >= $this->failureThreshold) {
            $this->state = 'open';
            $log = "Circuit breaker {$this->name}: OPEN after {$this->failureCount} consecutive failures";
            error_log($log);
        }
    }

    public function recordSuccess(): void
    {
        $this->failureCount = 0;
        $this->lastSuccessTime = time();
        $this->state = 'closed';
        $this->halfOpen = false;
        $log = "Circuit breaker {$this->name}: CLOSED after success";
        error_log($log);
    }

    public function recordHalfOpenSuccess(): void
    {
        $this->state = 'closed';
        $this->failureCount = 0;
        $this->halfOpen = false;
        $log = "Circuit breaker {$this->name}: Half-open success, CLOSED";
        error_log($log);
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function getFailureCount(): int
    {
        return $this->failureCount;
    }

    public function getLastFailureTime(): ?int
    {
        return $this->lastFailureTime > 0 ? (int)$this->lastFailureTime : null;
    }

    public function getLastSuccessTime(): ?int
    {
        return $this->lastSuccessTime > 0 ? (int)$this->lastSuccessTime : null;
    }
}