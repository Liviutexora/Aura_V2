<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;
use Throwable;

class GenerateVapidKeysCommand extends Command
{
    protected $signature = 'webpush:generate-keys {--write-env : Salvează o singură pereche în .env fără a afișa secrete} {--env-file= : Fișier de mediu explicit; implicit .env din proiect}';

    protected $description = 'Generează chei VAPID locale fără a suprascrie o pereche existentă';

    public function handle(): int
    {
        if (! $this->option('write-env')) {
            $this->error('Folosește --write-env. Cheia privată nu este afișată în terminal.');

            return self::FAILURE;
        }
        $path = $this->option('env-file') ?: base_path('.env');
        $handle = fopen($path, 'c+');
        if (! $handle || ! flock($handle, LOCK_EX)) {
            $this->error('Fișierul .env nu poate fi blocat pentru scriere.');

            return self::FAILURE;
        }
        try {
            $contents = stream_get_contents($handle);
            if (preg_match('/^WEBPUSH_VAPID_(?:PUBLIC|PRIVATE)_KEY\s*=\s*["\']?[A-Za-z0-9_-]+/m', $contents)
                || (realpath($path) === realpath(base_path('.env')) && (config('webpush.vapid.private_key') || config('webpush.vapid.public_key')))) {
                $this->error('Există deja chei VAPID. Rotația necesită păstrarea și configurarea explicită a cheii anterioare.');

                return self::FAILURE;
            }
            $keys = VAPID::createVapidKeys();
            foreach (['WEBPUSH_VAPID_PUBLIC_KEY' => $keys['publicKey'], 'WEBPUSH_VAPID_PRIVATE_KEY' => $keys['privateKey']] as $key => $value) {
                $line = $key.'='.$value;
                $contents = preg_match('/^'.preg_quote($key, '/').'=.*/m', $contents)
                    ? preg_replace('/^'.preg_quote($key, '/').'=.*/m', $line, $contents) : rtrim($contents)."\n".$line."\n";
            }
            rewind($handle);
            if (fwrite($handle, $contents) !== strlen($contents)) {
                throw new \RuntimeException;
            }
            ftruncate($handle, strlen($contents));
            $this->info('Perechea VAPID a fost salvată în .env. Configurează subject/key_id și reîncarcă configurația; trimiterea nu a fost activată.');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Generarea VAPID nu a reușit. Verifică OpenSSL și permisiunile fișierului.');

            return self::FAILURE;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
