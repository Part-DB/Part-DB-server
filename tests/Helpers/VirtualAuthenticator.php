<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published
 *  by the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */
namespace App\Tests\Helpers;

/**
 * A minimal software implementation of a webauthn authenticator (ES256 only), to test the complete ceremonies.
 */
final class VirtualAuthenticator
{
    private const USER_PRESENT = 0x01;
    private const USER_VERIFIED = 0x04;
    private const ATTESTED_DATA = 0x40;

    private readonly \OpenSSLAsymmetricKey $key;
    private int $counter = 0;

    public function __construct(
        public string $credentialId = '',
        public string $userHandle = '',
        public bool $userVerified = true,
        public string $rpId = 'localhost',
        public string $origin = 'https://localhost',
    ) {
        $this->credentialId = $credentialId !== '' ? $credentialId : random_bytes(32);
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    }

    /**
     * Returns the public key in the COSE format
     */
    public function getPublicKey(): string
    {
        $ec = openssl_pkey_get_details($this->key)['ec'];

        //CBOR map: {1: 2 (EC2), 3: -7 (ES256), -1: 1 (P-256), -2: x, -3: y}
        return "\xA5\x01\x02\x03\x26\x20\x01"
            ."\x21\x58\x20".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT)
            ."\x22\x58\x20".str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    }

    /**
     * Answers a registration request (navigator.credentials.create())
     */
    public function create(string $options): string
    {
        $options = json_decode($options, true, 512, JSON_THROW_ON_ERROR);
        $this->userHandle = base64_decode(strtr($options['user']['id'], '-_', '+/'));

        $auth_data = $this->authenticatorData(self::ATTESTED_DATA)
            .str_repeat("\0", 16)
            .pack('n', strlen($this->credentialId)).$this->credentialId
            .$this->getPublicKey();

        return $this->response([
            'clientDataJSON' => self::encode($this->clientData('webauthn.create', $options['challenge'])),
            //CBOR map: {"fmt": "none", "attStmt": {}, "authData": bytes}
            'attestationObject' => self::encode("\xA3\x63fmt\x64none\x67attStmt\xA0\x68authData\x59".pack('n', strlen($auth_data)).$auth_data),
        ]);
    }

    /**
     * Answers an authentication request (navigator.credentials.get())
     */
    public function get(string $options): string
    {
        $options = json_decode($options, true, 512, JSON_THROW_ON_ERROR);
        $client_data = $this->clientData('webauthn.get', $options['challenge']);
        $auth_data = $this->authenticatorData();

        openssl_sign($auth_data.hash('sha256', $client_data, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $this->response([
            'clientDataJSON' => self::encode($client_data),
            'authenticatorData' => self::encode($auth_data),
            'signature' => self::encode($signature),
            'userHandle' => self::encode($this->userHandle),
        ]);
    }

    private function response(array $response): string
    {
        return json_encode([
            'id' => self::encode($this->credentialId),
            'rawId' => self::encode($this->credentialId),
            'type' => 'public-key',
            'response' => $response,
        ], JSON_THROW_ON_ERROR);
    }

    private function clientData(string $type, string $challenge): string
    {
        return json_encode([
            'type' => $type,
            'challenge' => rtrim(strtr($challenge, '+/', '-_'), '='),
            'origin' => $this->origin,
            'crossOrigin' => false,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function authenticatorData(int $flags = 0): string
    {
        $flags |= self::USER_PRESENT | ($this->userVerified ? self::USER_VERIFIED : 0);

        return hash('sha256', $this->rpId, true).chr($flags).pack('N', ++$this->counter);
    }

    private static function encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
