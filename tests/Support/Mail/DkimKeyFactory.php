<?php

declare(strict_types=1);

namespace QuestionAnswer\Tests\Support\Mail;

/**
 * Generates DKIM test keys, working around hosts whose OpenSSL has no config file.
 */
final class DkimKeyFactory
{
    /**
     * @return array{private: string, public: string}
     */
    public static function rsa(): array
    {
        $key = openssl_pkey_new(array_merge(self::options(), [
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]));

        if ($key === false || openssl_pkey_export($key, $private, null, array_merge(self::options(), [])) !== true) {
            throw new \RuntimeException('Could not generate an RSA key for DKIM.');
        }

        $details = openssl_pkey_get_details($key);

        if ($details === false) {
            throw new \RuntimeException('Could not read the RSA key details.');
        }

        return ['private' => (string) $private, 'public' => (string) $details['key']];
    }

    /**
     * @return array<string, string>
     */
    private static function options(): array
    {
        $configured = getenv('OPENSSL_CONF');

        if (is_string($configured) && $configured !== '' && is_file($configured)) {
            return ['config' => $configured];
        }

        $path = sys_get_temp_dir() . '/qa-openssl.cnf';

        if (!is_file($path)) {
            file_put_contents($path, "openssl_conf = default_conf\n[default_conf]\n");
        }

        return ['config' => $path];
    }
}
