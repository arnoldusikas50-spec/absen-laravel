<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\WebPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Web Push: vektor uji RFC 8291 Appendix A (interoperabilitas enkripsi),
 * alur subscribe guru, dan JWT VAPID pada pengiriman tes.
 */
class WebPushTest extends TestCase
{
    use RefreshDatabase;

    private function buatGuru(): User
    {
        $groupId = DB::table('groups')->where('name', 'guru')->value('id');
        if ($groupId === null) {
            $groupId = 2;
            DB::table('groups')->insert(['id' => $groupId, 'name' => 'guru', 'description' => '']);
        }
        $user = User::factory()->create();
        DB::table('users_groups')->insert(['user_id' => $user->id, 'group_id' => $groupId]);

        return $user;
    }

    public function test_enkripsi_sesuai_vektor_rfc8291_appendix_a(): void
    {
        $svc = new WebPushService;

        $uaPublic = WebPushService::base64UrlDecode(
            'BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4'
        );
        $asPublicExpected = WebPushService::base64UrlDecode(
            'BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8'
        );
        $salt = WebPushService::base64UrlDecode('DGv6ra1nlYgDCS1FRnbzlw');

        $body = $svc->encryptPayload(
            WebPushService::base64UrlEncode($uaPublic),
            'BTBZMqHH6r4Tts7J_aSIgg',
            'When I grow up, I want to be a watermelon',
            $salt,
            'yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw'
        );

        // Header aes128gcm: salt(16) || rs(4 BE=4096) || idlen(1=65) || as_public(65)
        $this->assertSame($salt, substr($body, 0, 16));
        $this->assertSame(4096, unpack('N', substr($body, 16, 4))[1]);
        $this->assertSame(65, ord($body[20]));
        $this->assertSame($asPublicExpected, substr($body, 21, 65));

        // Ciphertext terdekripsi dengan CEK/NONCE dari Appendix A RFC 8291.
        $cek = WebPushService::base64UrlDecode('oIhVW04MRdy2XN9CiKLxTg');
        $nonce = WebPushService::base64UrlDecode('4h_95klXJ5E_qnoN');
        $tag = substr($body, -16);
        $cipher = substr($body, 86, -16);
        $plain = openssl_decrypt($cipher, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);

        $this->assertSame('When I grow up, I want to be a watermelon'."\x02", $plain);
    }

    public function test_subscribe_dan_tes_kirim_melalui_push_service(): void
    {
        [$publicKey, $privateKey] = WebPushService::generateKeyPair();
        config()->set('webpush.public_key', $publicKey);
        config()->set('webpush.private_key', $privateKey);
        config()->set('webpush.subject', 'mailto:admin@sekolah.id');

        Http::fake([
            'push.example/*' => Http::response('', 201),
        ]);

        $guru = $this->buatGuru();
        $endpoint = 'https://push.example/subscriptions/abc123';
        [$uaPublic] = WebPushService::generateKeyPair();

        $this->actingAs($guru)->postJson('presensi/webpush/subscribe', [
            'endpoint' => $endpoint,
            'keys' => [
                'p256dh' => $uaPublic,
                'auth' => 'authsecretuji1234567',
            ],
        ])->assertOk()->assertJson(['status' => true]);

        $this->assertDatabaseHas('web_push_subscriptions', [
            'user_id' => $guru->id,
            'endpoint_hash' => hash('sha256', $endpoint),
        ]);

        $this->actingAs($guru)->postJson('presensi/webpush/test')
            ->assertOk()
            ->assertJson(['status' => true]);

        $terkirim = collect(Http::recorded())
            ->first(fn ($pair) => str_contains((string) $pair[0]->url(), 'push.example'));
        $this->assertNotNull($terkirim, 'Harus ada request ke push service.');
        [$request] = $terkirim;

        $authHeader = (string) $request->header('Authorization')[0];
        $this->assertStringStartsWith('vapid t=', $authHeader);
        $this->assertStringContainsString(', k='.$publicKey, $authHeader);
        $this->assertSame('aes128gcm', $request->header('Content-Encoding')[0]);

        // Verifikasi tanda tangan JWT ES256 dengan kunci publik VAPID.
        $this->assertSame(1, preg_match('/t=([^,]+),/', $authHeader, $m));
        $jwt = $m[1];
        $parts = explode('.', $jwt);
        $this->assertCount(3, $parts);
        $signatureRaw = WebPushService::base64UrlDecode($parts[2]);
        $der = $this->rawSignatureToDer($signatureRaw);
        $pem = "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200').WebPushService::base64UrlDecode($publicKey)), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
        $pubKey = openssl_pkey_get_public($pem);
        $this->assertNotFalse($pubKey);
        $this->assertSame(1, openssl_verify($parts[0].'.'.$parts[1], $der, $pubKey, OPENSSL_ALGO_SHA256));
    }

    public function test_key_endpoint_503_tanpa_konfigurasi_dan_berhasil_dengannya(): void
    {
        $guru = $this->buatGuru();

        config()->set('webpush.public_key', null);
        $this->actingAs($guru)->getJson('presensi/webpush/key')
            ->assertStatus(503)
            ->assertJson(['status' => false]);

        [$publicKey] = WebPushService::generateKeyPair();
        config()->set('webpush.public_key', $publicKey);
        $this->actingAs($guru)->getJson('presensi/webpush/key')
            ->assertOk()
            ->assertJson(['status' => true, 'data' => ['publicKey' => $publicKey]]);
    }

    /** JOSE raw r||s (64 byte) → DER SEQUENCE { INTEGER r, INTEGER s }. */
    private function rawSignatureToDer(string $raw): string
    {
        $encodeInt = static function (string $bytes): string {
            $bytes = ltrim($bytes, "\x00");
            if ($bytes === '') {
                $bytes = "\x00";
            }
            if ((ord($bytes[0]) & 0x80) !== 0) {
                $bytes = "\x00".$bytes;
            }

            return "\x02".chr(strlen($bytes)).$bytes;
        };

        $content = $encodeInt(substr($raw, 0, 32)).$encodeInt(substr($raw, 32, 32));

        return "\x30".chr(strlen($content)).$content;
    }
}
