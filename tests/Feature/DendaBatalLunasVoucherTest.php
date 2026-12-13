<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class DendaBatalLunasVoucherTest extends TestCase
{
    private int $adminId;

    private int $guruId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
        $this->adminId = $this->createUser('admin', 'Admin Uji');
        $this->guruId = $this->createUser('guru', 'Guru Uji');
    }

    public function test_batal_pembayaran_voucher_mengembalikan_redemption_tanpa_refund_poin(): void
    {
        // Baris legacy: pembayaran voucher dengan poin_digunakan masih 0.
        $redemptionId = (int) DB::table('reward_redemptions')->insertGetId([
            'user_id' => $this->guruId,
            'reward_id' => 1,
            'poin_digunakan' => 50,
            'status' => 'CLAIMED',
            'claimed_at' => '2026-11-10 09:00:00',
            'created_at' => '2026-11-10 09:00:00',
            'updated_at' => '2026-11-10 09:00:00',
        ]);
        $paymentId = $this->buatPembayaran([
            'poin_digunakan' => 0,
            'reward_redemption_id' => $redemptionId,
        ]);
        // Poin sudah ditukar saat redeem: saldo guru 100, tidak ada mutasi lain.
        $this->catatPoin(100);

        $this->actingAs(User::find($this->adminId))
            ->postJson(route('admin.presensi.denda.batal-lunas.batal_lunas'), [
                'user_id' => $this->guruId,
                'bulan' => 11,
                'tahun' => 2026,
            ])
            ->assertOk()->assertJson(['status' => true]);

        $this->assertSame('batal', DB::table('absensi_pembayaran_denda')->where('id', $paymentId)->value('status'));

        $redemption = DB::table('reward_redemptions')->where('id', $redemptionId)->first();
        $this->assertSame('APPROVED', $redemption->status);
        $this->assertNull($redemption->claimed_at);

        // Tautan unik dilepas: tanpa ini penerapan ulang voucher kena
        // UNIQUE(reward_redemption_id) dan voucher hilang dari daftar tersedia.
        $this->assertNull(DB::table('absensi_pembayaran_denda')->where('id', $paymentId)->value('reward_redemption_id'));

        // Tanpa refund poin: saldo guru tetap 100 (voucher yang hidup lagi,
        // bukan poin kembali + voucher hidup sekaligus).
        $this->assertSame(100, (int) DB::table('poin_history')->where('user_id', $this->guruId)->sum('poin'));
    }

    public function test_batal_pembayaran_poin_langsung_merefund_poin(): void
    {
        $paymentId = $this->buatPembayaran([
            'poin_digunakan' => 30,
            'reward_redemption_id' => null,
        ]);
        $this->catatPoin(100);
        $this->catatPoin(-30);

        $this->actingAs(User::find($this->adminId))
            ->postJson(route('admin.presensi.denda.batal-lunas.batal_lunas'), [
                'user_id' => $this->guruId,
                'bulan' => 11,
                'tahun' => 2026,
            ])
            ->assertOk()->assertJson(['status' => true]);

        $this->assertSame('batal', DB::table('absensi_pembayaran_denda')->where('id', $paymentId)->value('status'));
        $this->assertSame(100, (int) DB::table('poin_history')->where('user_id', $this->guruId)->sum('poin'));
    }

    private function buatPembayaran(array $overrides = []): int
    {
        return (int) DB::table('absensi_pembayaran_denda')->insertGetId(array_merge([
            'user_id' => $this->guruId,
            'bulan' => 11,
            'tahun' => 2026,
            'total_denda' => 50000,
            'nominal_bayar' => 50000,
            'metode_bayar' => 'POIN',
            'poin_digunakan' => 30,
            'reward_redemption_id' => null,
            'status' => 'lunas',
            'keterangan' => 'Pemotongan denda',
            'tanggal_bayar' => '2026-11-10',
            'paid_at' => '2026-11-10 09:00:00',
            'paid_by' => $this->adminId,
            'idempotency_key' => null,
            'created_at' => '2026-11-10 09:00:00',
            'updated_at' => '2026-11-10 09:00:00',
        ], $overrides));
    }

    private function catatPoin(int $poin): void
    {
        DB::table('poin_history')->insert([
            'user_id' => $this->guruId,
            'poin' => $poin,
            'tipe' => $poin >= 0 ? 'BONUS' : 'REDEEM',
            'keterangan' => 'Uji',
            'ref_id' => 'uji-'.uniqid(),
            'created_at' => '2026-11-10 09:00:00',
        ]);
    }

    private function createUser(string $roleName, string $nama): int
    {
        $id = (int) DB::table('users')->insertGetId([
            'username' => strtolower($roleName).'-'.uniqid(),
            'password' => 'x',
            'active' => 1,
            'first_name' => $nama,
            'last_name' => '',
            'created_on' => time(),
            'last_login' => time(),
        ]);

        $groupId = (int) DB::table('groups')->insertGetId(['name' => $roleName]);
        DB::table('users_groups')->insert(['user_id' => $id, 'group_id' => $groupId]);

        return $id;
    }

    private function createSchema(): void
    {
        Schema::create('users', function ($table): void {
            $table->increments('id');
            $table->string('username')->nullable();
            $table->string('password')->nullable();
            $table->integer('active')->default(1);
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->integer('created_on')->nullable();
            $table->integer('last_login')->nullable();
        });
        Schema::create('groups', function ($table): void {
            $table->increments('id');
            $table->string('name');
        });
        Schema::create('users_groups', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('group_id');
        });
        Schema::create('absensi_pembayaran_denda', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->integer('bulan');
            $table->integer('tahun');
            $table->decimal('total_denda', 15, 2)->default(0);
            $table->decimal('nominal_bayar', 15, 2)->default(0);
            $table->string('metode_bayar', 20)->default('TUNAI');
            $table->integer('poin_digunakan')->default(0);
            $table->unsignedInteger('reward_redemption_id')->nullable();
            $table->string('status', 20)->default('lunas');
            $table->text('keterangan')->nullable();
            $table->date('tanggal_bayar')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->unsignedInteger('paid_by')->nullable();
            $table->string('idempotency_key', 80)->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
        Schema::create('absensi_saldo_denda', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->string('tipe', 30);
            $table->decimal('nominal', 15, 2)->default(0);
            $table->decimal('saldo_akhir', 15, 2)->default(0);
            $table->unsignedInteger('pembayaran_id')->nullable();
            $table->text('keterangan')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->dateTime('created_at')->nullable();
        });
        Schema::create('reward_redemptions', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('reward_id');
            $table->integer('poin_digunakan')->default(0);
            $table->string('status', 20)->default('PENDING');
            $table->text('keterangan')->nullable();
            $table->dateTime('claimed_at')->nullable();
            $table->unsignedInteger('approved_by')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
        Schema::create('poin_history', function ($table): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->integer('poin')->default(0);
            $table->string('tipe', 20)->nullable();
            $table->string('keterangan', 255)->nullable();
            $table->string('ref_id', 100)->nullable();
            $table->dateTime('created_at')->nullable();
        });
    }
}
