<?php

declare(strict_types=1);

namespace QuestionAnswer\Core\Mail;

/**
 * The socket adapter, with certificate verification that cannot be switched off by configuration.
 *
 * `verify_peer`, `verify_peer_name` and `allow_self_signed` are set here and nowhere else; there is no
 * constructor flag to relax them, because a "temporarily" disabled verification in a config file
 * outlives the reason it was disabled.
 *
 * The certificate is verified against the **hostname** while the socket is opened to the **address**
 * that the SSRF guard checked — the same split the outbound HTTP client uses.
 */
final class StreamSmtpConnector implements SmtpConnector
{
    public function connect(string $address, int $port, bool $implicitTls, string $peerName, int $timeoutSeconds): SmtpConnection
    {
        $context = stream_context_create(['ssl' => self::contextOptions($peerName)]);

        $transport = $implicitTls ? 'ssl' : 'tcp';

        $socket = @stream_socket_client(
            sprintf('%s://%s:%d', $transport, $address, $port),
            $errorCode,
            $errorMessage,
            $timeoutSeconds,
            STREAM_CLIENT_CONNECT,
            $context
        );

        if ($socket === false) {
            throw SmtpFailure::because('the connection could not be established');
        }

        stream_set_timeout($socket, $timeoutSeconds);

        return new StreamSmtpConnection($socket, $implicitTls);
    }

    /**
     * The TLS context, exposed so a test can assert the policy rather than assume it.
     *
     * @return array<string, mixed>
     */
    public static function contextOptions(string $peerName): array
    {
        return [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => $peerName,
            'SNI_enabled' => true,
            // A downgrade to a version below TLS 1.2 is not something to negotiate with.
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ];
    }
}
