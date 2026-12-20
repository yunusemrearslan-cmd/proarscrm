<?php
/**
 * MockTelephonyProvider - Santral olmadan test ve demo için.
 * Tüm işlemler başarılı döner; gerçek çağrı kurulmaz.
 */
require_once __DIR__ . '/provider.php';

if (!class_exists('MockTelephonyProvider')) {
    class MockTelephonyProvider implements TelephonyProvider
    {
        private int $seq = 0;

        public function name(): string
        {
            return 'mock';
        }

        public function testConnection(): array
        {
            return ['ok' => true, 'message' => 'Mock sağlayıcı hazır. Gerçek arama yapılmaz.'];
        }

        private function channel(?string $channelId): string
        {
            if ($channelId !== null && $channelId !== '') {
                return $channelId;
            }
            $this->seq++;
            return 'mock-' . date('His') . '-' . getmypid() . '-' . $this->seq . '-' . bin2hex(random_bytes(5));
        }

        public function originate(string $extension, string $target, string $callerId, array $vars = []): array
        {
            return ['ok' => true, 'channel_id' => $this->channel(null), 'error' => null];
        }

        public function hangup(?string $channelId): array
        {
            return ['ok' => true, 'error' => null];
        }

        public function hold(?string $channelId, bool $hold): array
        {
            return ['ok' => true, 'error' => null];
        }

        public function mute(?string $channelId, bool $mute): array
        {
            return ['ok' => true, 'error' => null];
        }

        public function sendDTMF(?string $channelId, string $digits): array
        {
            return ['ok' => true, 'error' => null];
        }

        public function blindTransfer(?string $channelId, string $target): array
        {
            return ['ok' => true, 'error' => null];
        }

        public function attendedTransferInit(?string $channelId, string $target, array $vars = []): array
        {
            return ['ok' => true, 'channel_id' => $this->channel(null), 'bridge_id' => 'mock-bridge-' . date('His') . '-' . getmypid() . '-' . (++$this->seq) . '-' . bin2hex(random_bytes(4)), 'error' => null];
        }

        public function attendedTransferComplete(?string $channelId, ?string $consultChannelId, string $target, array $context = []): array
        {
            return ['ok' => true, 'error' => null];
        }

        public function attendedTransferCancel(?string $consultChannelId, array $context = []): array
        {
            return ['ok' => true, 'error' => null];
        }

        public function addCall(?string $channelId, string $target, array $vars = []): array
        {
            return ['ok' => true, 'channel_id' => $this->channel(null), 'bridge_id' => 'mock-bridge-' . date('His') . '-' . getmypid() . '-' . (++$this->seq) . '-' . bin2hex(random_bytes(4)), 'error' => null];
        }

        public function listActive(): array
        {
            return ['ok' => true, 'channels' => [], 'error' => null];
        }

        public function pollEvents(int $waitSeconds = 2): array
        {
            return [];
        }

        public function close(): void
        {
        }
    }
}
