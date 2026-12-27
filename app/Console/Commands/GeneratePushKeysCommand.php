<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;
use RuntimeException;

class GeneratePushKeysCommand extends Command
{
    protected $signature = 'erp:push-keys
                            {--subject=mailto:admin@rahimaenterprise.com : VAPID subject (mailto: or https:// URL)}';

    protected $description = 'Generate a fresh VAPID key pair for Web Push and print the 3 .env lines (never committed)';

    public function handle(): int
    {
        $keys = $this->generateVapidKeys();
        $subject = trim((string) $this->option('subject')) ?: 'mailto:admin@rahimaenterprise.com';

        $this->info('Paste these 3 lines into your live .env file (NEVER commit them to Git):');
        $this->newLine();
        $this->line('VAPID_PUBLIC_KEY='.$keys['publicKey']);
        $this->line('VAPID_PRIVATE_KEY='.$keys['privateKey']);
        $this->line('VAPID_SUBJECT='.$subject);
        $this->newLine();
        $this->comment('Then run: php artisan optimize:clear && php artisan optimize');

        return self::SUCCESS;
    }

    /**
     * @return array{publicKey: string, privateKey: string}
     */
    private function generateVapidKeys(): array
    {
        try {
            return VAPID::createVapidKeys();
        } catch (RuntimeException $e) {
            // Windows portable PHP fallback where openssl.cnf must be passed via 'config' option
            $candidate = dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'extras'.DIRECTORY_SEPARATOR.'ssl'.DIRECTORY_SEPARATOR.'openssl.cnf';
            if (! is_file($candidate)) {
                throw $e;
            }

            $key = openssl_pkey_new([
                'curve_name' => 'prime256v1',
                'private_key_type' => OPENSSL_KEYTYPE_EC,
                'config' => $candidate,
            ]);

            if ($key === false) {
                throw $e;
            }

            $details = openssl_pkey_get_details($key);
            if (! is_array($details) || empty($details['ec']['x']) || empty($details['ec']['y']) || empty($details['ec']['d'])) {
                throw $e;
            }

            $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
            $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
            $d = str_pad($details['ec']['d'], 32, "\0", STR_PAD_LEFT);

            $base64Url = static fn (string $bin): string => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');

            return [
                'publicKey' => $base64Url("\x04".$x.$y),
                'privateKey' => $base64Url($d),
            ];
        }
    }
}
