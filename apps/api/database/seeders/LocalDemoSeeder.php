<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Commerce\Actions\CatalogService;
use App\Modules\Commerce\Actions\PlaceOrder;
use App\Modules\Commerce\Models\Order;
use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Models\ProductVariant;
use App\Modules\Commerce\Models\ShippingRate;
use App\Modules\Community\Actions\ListingActions;
use App\Modules\Community\Models\ForumCategory;
use App\Modules\Events\Actions\Attendance;
use App\Modules\Events\Actions\Committee;
use App\Modules\Events\Actions\EventLifecycle;
use App\Modules\Events\Actions\Packages;
use App\Modules\Events\Actions\PaidEvents;
use App\Modules\Events\Actions\PrizeDraws;
use App\Modules\Events\Actions\Tickets;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventPrize;
use App\Modules\Finance\Actions\IssueInvoice;
use App\Modules\Finance\Actions\RecordIncome;
use App\Modules\Finance\Actions\SubmitExpense;
use App\Modules\Finance\Actions\SubmitPayment;
use App\Modules\Finance\Actions\VerifyPayment;
use App\Modules\Finance\Dues\Actions\GenerateDues;
use App\Modules\Finance\Enums\InvoicePurpose;
use App\Modules\Finance\Models\FeeSchedule;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\Invoice;
use App\Modules\Governance\Actions\BoardService;
use App\Modules\Governance\Actions\Decisions;
use App\Modules\Governance\Elections\Actions\Candidates;
use App\Modules\Governance\Elections\Actions\Setup;
use App\Modules\Governance\Elections\ElectionAccess;
use App\Modules\Governance\Elections\Models\Election;
use App\Modules\Governance\Elections\Models\ElectionPosition;
use App\Modules\Governance\Models\BoardAssignment;
use App\Modules\Governance\Models\Decision;
use App\Modules\Governance\Models\Position;
use App\Modules\Governance\Models\Role;
use App\Modules\Governance\Models\SystemAdmin;
use App\Modules\Governance\Models\Term;
use App\Modules\Membership\Actions\JoinChapter;
use App\Modules\Membership\Actions\RecordPrivater;
use App\Modules\Membership\Models\MemberProfile;
use App\Modules\Organization\Documents\Documents;
use App\Modules\Organization\Documents\OrgDocument;
use App\Modules\Organization\Models\Organization;
use App\Modules\Organization\Models\OrgUnit;
use App\Modules\Partners\Actions\Applications;
use App\Modules\Partners\Actions\Engagement;
use App\Modules\Partners\Actions\Reviews;
use App\Modules\Partners\Actions\Subscriptions;
use App\Modules\Partners\Actions\Vouchers;
use App\Modules\Partners\Models\Partner;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Data fiktif untuk local saja. Jangan isi data orang sungguhan. */
class LocalDemoSeeder extends Seeder
{
    /** Password akun contoh. Hanya berlaku di database local. */
    public const PASSWORD = 'contoh-lokal-123';

    public function run(): void
    {
        if (! $this->allowed()) {
            return;
        }

        DB::transaction(function () {
            $regional = $this->organization('Regional Contoh Barat', 'regional', Organization::national());
            $chapter = $this->organization('Chapter Contoh A', 'chapter', $regional);
            $this->organization('Chapter Contoh B', 'chapter', $regional);

            $this->account('baru@example.test', 'Akun Tanpa Keanggotaan');
            $this->account('calonketua@example.test', 'Calon Ketua Contoh');

            $member = $this->member($this->account('anggota@example.test', 'Anggota Contoh'), 'anggota_chapter', 'DEMO-0001');
            if (! $member->activeMembership()->exists()) {
                app(JoinChapter::class)->handle($member, $chapter, Carbon::parse('2026-01-15'));
                $member->motorcycles()->create(['variant' => 'Nouvo Z', 'year' => 2010, 'color' => 'Biru']);
            }

            $privater = $this->member($this->account('privater@example.test', 'Privater Contoh'), 'privater', 'DEMO-0002');
            if (! $privater->activeMembership()->exists()) {
                app(RecordPrivater::class)->handle($privater, Carbon::parse('2026-02-01'));
            }

            $this->board($regional, $chapter, $member, $privater);
            $this->finance($regional, $chapter, $member, $privater);
            $this->governance($regional, $member);
            $this->election($regional);
            $this->forum($chapter);
            $this->partners($regional, $chapter);
            $this->events($chapter, $member);
            $this->shop($chapter);
            $this->paidOrder();
            $this->packages($chapter);
            $this->doorprize();
        });
    }

    protected function allowed(): bool
    {
        return app()->environment('local');
    }

    /** Pengurus contoh: pusat, regional, dan dua chapter, dengan nama jabatan bebas. */
    private function board(Organization $regional, Organization $chapter, MemberProfile $member, MemberProfile $privater): void
    {
        $admin = $this->account('admin@example.test', 'Admin Sistem Contoh');
        SystemAdmin::query()->firstOrCreate(['user_id' => $admin->id], ['granted_at' => now()]);

        if (Term::query()->exists()) {
            return;
        }

        $chapterB = Organization::query()->where('name', 'Chapter Contoh B')->sole();
        $headB = $this->member($this->account('ketuab@example.test', 'Ketua Chapter B Contoh'), 'anggota_chapter', 'DEMO-0003');
        if (! $headB->activeMembership()->exists()) {
            app(JoinChapter::class)->handle($headB, $chapterB, Carbon::parse('2026-01-15'));
        }

        // Tanggal relatif agar contoh tidak kedaluwarsa.
        $current = [
            'name' => 'Periode Contoh', 'starts_on' => now()->subMonths(6)->toDateString(),
            'ends_on' => now()->addYears(2)->toDateString(),
        ];
        $boards = app(BoardService::class);

        $history = Term::query()->create([
            'organization_id' => $chapter->id, 'name' => 'Periode Lama', 'status' => 'selesai',
            'starts_on' => now()->subYears(3)->toDateString(), 'ends_on' => now()->subYear()->toDateString(),
        ]);
        $old = Position::query()->create([
            'organization_id' => $chapter->id, 'organization_type' => 'chapter', 'name' => 'Humas Lama', 'level' => 'inti',
        ]);
        BoardAssignment::query()->create([
            'organization_id' => $chapter->id, 'term_id' => $history->id, 'position_id' => $old->id,
            'member_profile_id' => $member->id, 'status' => 'selesai',
            'starts_on' => $history->starts_on, 'ends_on' => $history->ends_on,
        ]);

        foreach ([
            [Organization::national(), $privater, 'Ketua Umum'],
            [$regional, $member, 'Koordinator Wilayah'],
            [$chapter, $member, 'Kepala Suku'],
            [$chapterB, $headB, 'Ketua'],
        ] as [$organization, $head, $title]) {
            $boards->appointHead($organization, [
                'member_number' => $head->member_number, 'position_name' => $title,
                'mandate_basis' => 'Data contoh', 'term' => $current,
            ], $admin);
        }
    }

    /** Rekening, tarif, bendahara, dan tagihan contoh. Nomor rekeningnya fiktif. */
    private function finance(Organization $regional, Organization $chapter, MemberProfile $member, MemberProfile $privater): void
    {
        $national = Organization::national();

        foreach ([[$national, '0000000001'], [$regional, '0000000002'], [$chapter, '0000000003']] as [$organization, $number]) {
            FinancialAccount::query()->firstOrCreate(
                ['organization_id' => $organization->id, 'type' => 'umum', 'status' => 'aktif'],
                [
                    'organization_type' => $organization->type->value, 'name' => 'Kas umum',
                    'bank_name' => 'Bank Contoh', 'account_number' => $number, 'account_holder' => 'Rekening Contoh',
                    // Saldo awal contoh; hanya bisa diisi saat kas dibuat.
                    'opening_balance' => 5_000_000,
                ],
            );
        }

        foreach ([
            [$chapter, InvoicePurpose::Renewal, 50_000, false],
            [$national, InvoicePurpose::Renewal, 15_000, false],
            [$regional, InvoicePurpose::ChapterAnnualDue, 100_000, true],
            [$chapter, InvoicePurpose::MemberRegistration, 25_000, false],
            [$national, InvoicePurpose::MemberRegistration, 15_000, false],
            [$regional, InvoicePurpose::ChapterRegistration, 200_000, false],
        ] as [$organization, $purpose, $amount, $partial]) {
            FeeSchedule::query()->firstOrCreate(
                ['organization_id' => $organization->id, 'purpose' => $purpose->value, 'effective_from' => '2026-01-01'],
                ['amount' => $amount, 'period_unit' => $organization->is($national) ? 'bulan' : 'tahun', 'allows_partial' => $partial],
            );
        }

        // Bendahara contoh di tiap tingkat.
        foreach ([
            [$chapter, 'bendahara_chapter', 'bendahara@example.test', 'DEMO-0004', $chapter],
            [$regional, 'bendahara_regional', 'bendaharareg@example.test', 'DEMO-0005', $chapter],
            [$national, 'bendahara_pusat', 'bendaharapusat@example.test', 'DEMO-0006', $chapter],
        ] as [$organization, $role, $email, $number, $home]) {
            $profile = $this->member($this->account($email, 'Bendahara Contoh '.$organization->type->value), 'anggota_chapter', $number);
            if (! $profile->activeMembership()->exists()) {
                app(JoinChapter::class)->handle($profile, $home, Carbon::parse('2026-01-15'));
            }

            $term = Term::query()->where('organization_id', $organization->id)->where('status', 'aktif')->first();
            $position = Position::query()->firstOrCreate(
                ['organization_id' => $organization->id, 'name' => 'Pemegang Kas Contoh'],
                ['organization_type' => $organization->type->value, 'level' => 'inti', 'role_id' => Role::query()->where('code', $role)->sole()->id],
            );
            if ($term !== null && ! BoardAssignment::query()->where('position_id', $position->id)->exists()) {
                app(BoardService::class)->assign($term, [
                    'position_id' => $position->id, 'member_number' => $number,
                ], User::findByEmail('admin@example.test'));
            }
        }

        // Voting butuh minimal tiga pengurus inti di pusat dan regional.
        foreach ([[$regional, 'DEMO-0007', 'sekretarisreg@example.test'], [$national, 'DEMO-0008', 'sekretarispusat@example.test']] as [$organization, $number, $email]) {
            $profile = $this->member($this->account($email, 'Sekretaris Contoh '.$organization->type->value), 'anggota_chapter', $number);
            if (! $profile->activeMembership()->exists()) {
                app(JoinChapter::class)->handle($profile, $chapter, Carbon::parse('2026-01-15'));
            }
            $term = Term::query()->where('organization_id', $organization->id)->where('status', 'aktif')->first();
            $position = Position::query()->firstOrCreate(
                ['organization_id' => $organization->id, 'name' => 'Sekretaris Contoh'],
                ['organization_type' => $organization->type->value, 'level' => 'inti'],
            );
            if ($term !== null && ! BoardAssignment::query()->where('position_id', $position->id)->exists()) {
                app(BoardService::class)->assign($term, [
                    'position_id' => $position->id, 'member_number' => $number,
                ], User::findByEmail('admin@example.test'));
            }
        }

        $this->dues($national, $regional, $chapter, $privater);

        $issue = app(IssueInvoice::class);
        $issue->handle($chapter, $member, InvoicePurpose::Renewal, 'contoh', $member->id, "contoh-anggota-{$member->id}");
        $issue->handle($national, $privater, InvoicePurpose::Renewal, 'contoh', $privater->id, "contoh-privater-{$privater->id}");
        $issue->handle($regional, $chapter, InvoicePurpose::ChapterAnnualDue, 'contoh', $chapter->id, "contoh-chapter-{$chapter->id}");
    }

    /** Kategori forum contoh: publik, khusus anggota, dan khusus satu chapter. */
    private function forum(Organization $chapter): void
    {
        foreach ([
            [Organization::national(), 'Info Umum', 'publik'],
            [Organization::national(), 'Obrolan Nasional', 'anggota'],
            [$chapter, 'Kopdar Chapter', 'chapter'],
        ] as [$organization, $name, $visibility]) {
            ForumCategory::query()->firstOrCreate(
                ['organization_id' => $organization->id, 'name' => $name],
                ['organization_type' => $organization->type->value, 'visibility' => $visibility],
            );
        }
    }

    /** Mitra contoh: satu aktif milik akun usaha, satu milik anggota yang menunggu diperiksa. Berkasnya gambar polos. */
    private function partners(Organization $regional, Organization $chapter): void
    {
        ForumCategory::query()->where('name', 'Obrolan Nasional')->update(['relevant_bengkel' => true, 'relevant_toko' => true]);
        if (Partner::query()->exists()) {
            return;
        }
        $national = Organization::national();
        $term = Term::query()->where('organization_id', $national->id)->where('status', 'aktif')->first();
        if ($term === null) {
            return;
        }

        $staff = $this->member($this->account('divisimitra@example.test', 'Divisi Mitra Contoh'), 'anggota_chapter', 'DEMO-0009');
        if (! $staff->activeMembership()->exists()) {
            app(JoinChapter::class)->handle($staff, $chapter, Carbon::parse('2026-01-15'));
        }
        $unit = OrgUnit::query()->firstOrCreate(['organization_id' => $national->id, 'function' => 'mitra'], ['name' => 'Divisi Mitra Contoh']);
        $position = Position::query()->firstOrCreate(
            ['organization_id' => $national->id, 'name' => 'Pemeriksa Mitra Contoh'],
            ['organization_type' => 'nasional', 'org_unit_id' => $unit->id, 'level' => 'divisi', 'role_id' => Role::query()->where('code', 'divisi_mitra')->sole()->id],
        );
        if (! BoardAssignment::query()->where('position_id', $position->id)->exists()) {
            app(BoardService::class)->assign($term, ['position_id' => $position->id, 'member_number' => 'DEMO-0009'], User::findByEmail('admin@example.test'));
        }

        $owner = $this->account('mitra@example.test', 'Pemilik Bengkel Contoh');
        $partner = $this->application($owner, $regional, 'bengkel', 'Bengkel Contoh');
        app(Subscriptions::class)->subscribe($owner, $partner, 'premium', 'contoh');
        app(Subscriptions::class)->approve($staff->user, $partner);
        $invoice = Invoice::query()->findOrFail($partner->subscriptions()->sole()->invoice_id);
        $payment = app(SubmitPayment::class)->handle($owner, $invoice, $this->picture(2), [
            'amount' => $invoice->amount, 'transferred_on' => now('Asia/Jakarta')->toDateString(),
        ]);
        app(VerifyPayment::class)->handle(User::findByEmail('bendaharapusat@example.test'), $payment);

        $member = User::findByEmail('anggota@example.test');
        app(ListingActions::class)->createForPartner($owner, $partner->refresh(), [
            'category' => 'sparepart', 'title' => 'Kampas rem contoh', 'description' => 'Data contoh.',
            'price' => 85_000, 'condition' => 'baru', 'location' => 'Kota Contoh',
        ], 'contoh-listing');
        app(Reviews::class)->create($member, $partner, 5, 'Pengerjaan rapi (ulasan contoh).');
        app(Engagement::class)->view($partner, $member, 'direktori');
        app(Engagement::class)->whatsappClick($member, $partner, 'direktori');
        $voucher = app(Vouchers::class)->create($owner, $partner, [
            'title' => 'Potongan servis contoh', 'terms' => 'Sekali pakai.', 'quota' => 10,
            'valid_from' => now('Asia/Jakarta')->toDateString(), 'valid_until' => now('Asia/Jakarta')->addMonths(2)->toDateString(),
        ]);
        app(Vouchers::class)->decide($staff->user, $voucher, true, null);

        $pending = $this->application($member, $regional, 'toko', 'Toko Contoh');
        app(Subscriptions::class)->subscribe($member, $pending, 'pro', 'contoh');
    }

    private function application(User $owner, Organization $regional, string $kind, string $name): Partner
    {
        $applications = app(Applications::class);
        $partner = $applications->create($owner, [
            'kind' => $kind, 'regional_id' => $regional->id, 'business_name' => $name, 'address' => 'Jalan Contoh 1',
            'maps_url' => 'https://maps.example.com/contoh', 'hours' => '09.00-17.00', 'services' => 'Layanan contoh',
            'whatsapp' => '6281200000000',
        ]);
        foreach ($kind === 'bengkel' ? ['ktp', 'tampak_depan', 'area_kerja'] : ['ktp', 'stok'] as $type) {
            $applications->addDocument($owner, $partner, $type, $this->picture(1));
        }

        return $partner;
    }

    /** Dua event gratis contoh: satu terbuka dan satu sedang berjalan dengan kas, anggaran, dan peserta. */
    private function events(Organization $chapter, MemberProfile $member): void
    {
        if (Event::query()->exists()) {
            return;
        }

        $head = User::findByEmail('anggota@example.test');
        $treasurer = User::findByEmail('bendahara@example.test');
        $lifecycle = app(EventLifecycle::class);
        $create = fn (string $type, string $title, Carbon $start) => $lifecycle->create($head, $chapter, [
            'type' => $type, 'title' => $title, 'location' => 'Lapangan Contoh', 'quota' => 50,
            'starts_at' => $start, 'ends_at' => $start->copy()->addHours(3),
        ]);

        $open = $create('touring', 'Touring Contoh', now()->addDays(20));
        $lifecycle->move($head, $open, 'dibuka');

        $running = $create('kopdar', 'Kopdar Contoh', now()->subHour());
        $lifecycle->move($head, $running, 'dibuka');
        app(Committee::class)->add($head, $running, 'DEMO-0004', 'bendahara', null);
        $running->budgetLines()->create(['category' => 'konsumsi', 'planned_amount' => 500_000]);
        $general = FinancialAccount::query()->where('organization_id', $chapter->id)->where('type', 'umum')->sole();
        $cash = FinancialAccount::query()->create([
            'organization_id' => $chapter->id, 'organization_type' => 'chapter', 'event_id' => $running->id,
            'type' => 'event', 'name' => 'Kas event: Kopdar Contoh', 'bank_name' => $general->bank_name,
            'account_number' => $general->account_number, 'account_holder' => $general->account_holder,
        ]);
        app(RecordIncome::class)->handle($treasurer, $cash, [
            'category' => 'donasi', 'amount' => 1_000_000, 'received_on' => now('Asia/Jakarta')->toDateString(),
            'donor_name' => 'Donatur Contoh', 'description' => 'Donasi contoh.',
        ], "contoh-donasi-{$running->id}");
        app(SubmitExpense::class)->handle($treasurer, $chapter, [
            'account_id' => $cash->id, 'purpose' => 'event', 'category' => 'konsumsi', 'amount' => 300_000,
            'recipient_name' => 'Penyedia Contoh', 'description' => 'Konsumsi contoh.', 'is_beneficiary' => false,
        ], "contoh-belanja-{$running->id}");
        app(Attendance::class)->registerGuest($running, 'Peserta Contoh', '081200000001', "contoh-hadir-{$running->id}");
        app(Attendance::class)->registerMember($head, $member, $running, "contoh-hadir-anggota-{$running->id}");
        $lifecycle->move($head, $running, 'berjalan');
    }

    /** Toko chapter contoh: kas merchandise, ongkir, dan dua produk. Rekeningnya fiktif. */
    private function shop(Organization $chapter): void
    {
        FinancialAccount::query()->firstOrCreate(
            ['organization_id' => $chapter->id, 'type' => 'merchandise', 'status' => 'aktif'],
            [
                'organization_type' => 'chapter', 'name' => 'Kas merchandise',
                'bank_name' => 'Bank Contoh', 'account_number' => '0000000009', 'account_holder' => 'Rekening Contoh',
            ],
        );
        if (Product::query()->exists()) {
            return;
        }
        ShippingRate::query()->create(['organization_id' => $chapter->id, 'name' => 'Kurir contoh', 'fee' => 15_000]);
        ShippingRate::query()->create(['organization_id' => $chapter->id, 'name' => 'Ambil di sekretariat', 'fee' => 0, 'is_pickup' => true]);

        $seller = User::findByEmail('bendahara@example.test');
        $catalog = app(CatalogService::class);
        $shirt = $catalog->create($seller, $chapter, [
            'name' => 'Kaus Contoh', 'description' => 'Data contoh.', 'base_price' => 100_000, 'mode' => 'stok', 'status' => 'aktif',
            'size_surcharges' => ['2XL' => 10_000], 'long_sleeve_surcharge' => 15_000,
        ]);
        foreach ([['M', 'pendek', 10], ['L', 'panjang', 5], ['2XL', 'pendek', 3]] as [$size, $sleeve, $stock]) {
            $catalog->addVariant($seller, $shirt, [
                'sku' => "KAUS-{$size}-{$sleeve}", 'size' => $size, 'sleeve' => $sleeve, 'color' => 'Hitam', 'stock' => $stock,
            ]);
        }
        $jacket = $catalog->create($seller, $chapter, [
            'name' => 'Jaket Pre-order Contoh', 'base_price' => 250_000, 'mode' => 'preorder', 'status' => 'aktif',
            'preorder_closes_at' => now()->addMonth(), 'preorder_quota' => 30,
        ]);
        $catalog->addVariant($seller, $jacket, ['sku' => 'JAKET-L', 'size' => 'L', 'color' => 'Biru']);
    }

    /** Satu pesanan contoh yang sudah dibayar, untuk mencoba proses dan pengiriman. */
    private function paidOrder(): void
    {
        if (Order::query()->whereNotNull('paid_at')->exists()) {
            return;
        }
        $buyer = User::findByEmail('privater@example.test');
        $variant = ProductVariant::query()->where('sku', 'KAUS-L-panjang')->firstOrFail();
        $rate = ShippingRate::query()->where('organization_id', $variant->product->organization_id)->where('is_pickup', false)->firstOrFail();
        $order = app(PlaceOrder::class)->handle($buyer, [
            'items' => [['variant_id' => $variant->id, 'quantity' => 1]], 'shipping_rate_id' => $rate->id,
            'recipient_name' => 'Penerima Contoh', 'recipient_phone' => '080000000000', 'address' => 'Jalan Contoh 1',
        ], 'contoh-pesanan-dibayar');
        $payment = app(SubmitPayment::class)->handle($buyer, $order->invoice, $this->picture(3), [
            'amount' => $order->total, 'transferred_on' => now('Asia/Jakarta')->toDateString(),
        ]);
        app(VerifyPayment::class)->handle(User::findByEmail('bendahara@example.test'), $payment);
    }

    /** Event berbayar dengan paket kaus, satu tiket paket lunas. */
    private function packages(Organization $chapter): void
    {
        if (Event::query()->where('title', 'Jambore Contoh')->exists()) {
            return;
        }
        $head = User::findByEmail('anggota@example.test');
        $treasurer = User::findByEmail('bendahara@example.test');
        $lifecycle = app(EventLifecycle::class);
        $start = now()->addDays(15);
        $event = $lifecycle->create($head, $chapter, [
            'type' => 'kopdar', 'title' => 'Jambore Contoh', 'location' => 'Lapangan Contoh', 'quota' => 50,
            'starts_at' => $start, 'ends_at' => $start->copy()->addHours(6),
        ]);
        $lifecycle->move($head, $event, 'dibuka');
        $paid = app(PaidEvents::class);
        $paid->decide($treasurer, $paid->submit($head, $event, 'Biaya sewa lapangan.', 'Satu tiket paket.'), true, null);
        $general = FinancialAccount::query()->where('organization_id', $chapter->id)->where('type', 'umum')->sole();
        FinancialAccount::query()->create([
            'organization_id' => $chapter->id, 'organization_type' => 'chapter', 'event_id' => $event->id,
            'type' => 'event', 'name' => 'Kas event: Jambore Contoh', 'bank_name' => $general->bank_name,
            'account_number' => $general->account_number, 'account_holder' => $general->account_holder,
        ]);
        $packages = app(Packages::class);
        $event = $packages->settings($head, $event->refresh(), [
            'package_deadline_at' => now()->addDays(10), 'handover' => 'keduanya', 'shipping_fee' => 15_000,
        ]);
        $type = $paid->saveType($head, $event, null, [
            'name' => 'Paket Kaus', 'price' => 50_000, 'quota' => 40, 'payment_hours' => 48,
            'sales_start_at' => now()->subDay(), 'sales_end_at' => $start,
        ]);
        $shirt = Product::query()->where('name', 'Kaus Contoh')->firstOrFail();
        $type = $packages->setItems($head, $type, [['product_id' => $shirt->id, 'quantity' => 1, 'unit_price' => 75_000]]);
        $paid->setSales($head, $type, 'dibuka');

        $buyer = User::findByEmail('privater@example.test');
        $variant = ProductVariant::query()->where('sku', 'KAUS-M-pendek')->firstOrFail();
        $ticket = app(Tickets::class)->buy($buyer, $event, $type->id, 'Privater Contoh', 'contoh-paket', [
            'goods' => [['bundle_item_id' => $type->bundleItems->first()->id, 'variant_id' => $variant->id]], 'handover_method' => 'ambil',
        ]);
        $payment = app(SubmitPayment::class)->handle($buyer, $ticket->invoice, $this->picture(4), [
            'amount' => $ticket->price, 'transferred_on' => now('Asia/Jakarta')->toDateString(),
        ]);
        app(VerifyPayment::class)->handle($treasurer, $payment);
    }

    /** Hadiah pada kopdar yang sedang berjalan, dengan dua peserta sudah check-in. */
    private function doorprize(): void
    {
        $event = Event::query()->where('title', 'Kopdar Contoh')->where('status', 'berjalan')->first();
        if ($event === null || EventPrize::query()->exists()) {
            return;
        }
        $head = User::findByEmail('anggota@example.test');
        $attendance = app(Attendance::class);
        foreach (['Tamu Contoh Satu' => '081200000011', 'Tamu Contoh Dua' => '081200000012'] as $name => $phone) {
            $guest = $attendance->registerGuest($event, $name, $phone, "contoh-undian-{$phone}");
            $attendance->checkIn($head, $event, null, $guest->id);
        }
        app(PrizeDraws::class)->save($head, $event, null, [
            'name' => 'Helm Contoh', 'quantity' => 1, 'source' => 'sumbangan', 'donor_name' => 'Donatur Contoh',
            'estimated_value' => 300_000, 'draw_method' => 'aplikasi',
        ]);
    }

    /** Gambar polos sebagai pengganti berkas; tidak pernah berkas asli. */
    /** Dewan pengawas, dokumen organisasi, dan satu keputusan yang bisa dibanding. Semua berkas fiktif. */
    private function governance(Organization $regional, MemberProfile $member): void
    {
        $national = Organization::national();
        $admin = User::findByEmail('admin@example.test');

        $profile = $this->member($this->account('pengawas@example.test', 'Dewan Pengawas Contoh'), 'anggota_chapter', 'DEMO-0010');
        if (! $profile->activeMembership()->exists()) {
            app(JoinChapter::class)->handle($profile, $member->activeMembership()->sole()->organization, Carbon::parse('2026-01-15'));
        }
        $unit = OrgUnit::query()->updateOrCreate(['organization_id' => $national->id, 'name' => 'Dewan pengawas'], ['function' => 'pengawas']);
        $position = Position::query()->updateOrCreate(
            ['organization_id' => $national->id, 'name' => 'Pengawas Contoh'],
            [
                'organization_type' => 'nasional', 'level' => 'divisi', 'org_unit_id' => $unit->id,
                'role_id' => Role::query()->where('code', 'dewan_pengawas')->sole()->id,
            ],
        );
        $term = Term::query()->where('organization_id', $national->id)->where('status', 'aktif')->first();
        if ($term !== null && ! BoardAssignment::query()->where('position_id', $position->id)->exists()) {
            app(BoardService::class)->assign($term, ['position_id' => $position->id, 'member_number' => 'DEMO-0010'], $admin);
        }

        if (! OrgDocument::query()->exists()) {
            $documents = app(Documents::class);
            foreach ([
                ['ad_art', 'AD/ART Contoh', 'publik'],
                ['sk', 'SK Contoh untuk Anggota', 'anggota'],
                ['lainnya', 'Catatan Pengurus Contoh', 'pengurus'],
            ] as [$type, $title, $visibility]) {
                $documents->publish($admin, $documents->create($admin, $national, [
                    'type' => $type, 'title' => $title, 'version' => '1', 'issued_on' => '2026-01-01', 'visibility' => $visibility,
                ], $this->paper()));
            }
        }

        if (! Decision::query()->exists()) {
            app(Decisions::class)->record($admin, $regional, [
                'type' => 'penangguhan', 'subject_label' => 'Penangguhan contoh', 'member_number' => $member->member_number,
                'basis' => 'Data contoh untuk mencoba banding.',
            ], null);
        }
    }

    /** Satu musda contoh pada tahap pendaftaran, lengkap dengan panitia dan dua calon fiktif. */
    private function election(Organization $regional): void
    {
        $chair = User::findByEmail('privater@example.test');
        $document = OrgDocument::query()->where('type', 'sk')->where('status', 'berlaku')->first();
        if (Election::query()->exists() || $chair === null || $document === null
            || ! app(ElectionAccess::class)->canOrganize($chair, $regional)) {
            return;
        }

        $setup = app(Setup::class);
        $election = $setup->create($chair, $regional, [
            'target_term' => [
                'name' => 'Periode Berikutnya Contoh', 'starts_on' => now()->addYears(2)->addDay()->toDateString(),
                'ends_on' => now()->addYears(4)->toDateString(),
            ],
            'registration_opens_at' => now()->subDay()->toIso8601String(), 'registration_closes_at' => now()->addDays(7)->toIso8601String(),
            'voting_starts_at' => now()->addDays(8)->toIso8601String(), 'voting_ends_at' => now()->addDays(10)->toIso8601String(),
        ]);
        $setup->formCommittee($chair, $election, [
            ['member_number' => 'DEMO-0004', 'role' => 'ketua'], ['member_number' => 'DEMO-0005', 'role' => 'bendahara'],
        ], $document->id);
        $nominator = User::findByEmail('bendahara@example.test');
        $screener = User::findByEmail('bendaharareg@example.test');
        $election = $setup->openRegistration($nominator, $election);

        $candidates = app(Candidates::class);
        foreach (['DEMO-0001', 'DEMO-0003'] as $number) {
            $candidate = $candidates->nominate($nominator, $election, [
                'member_number' => $number, 'position_id' => ElectionPosition::query()->where('election_id', $election->id)->value('position_id'),
                'vision' => 'Visi contoh', 'mission' => 'Misi contoh',
            ]);
            $candidates->consent($candidate->member->user, $candidate, true);
            $candidates->screen($screener, $candidate->refresh(), true, null);
        }
    }

    private function paper(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'contoh');
        file_put_contents($path, "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");

        return new UploadedFile($path, 'contoh.pdf', 'application/pdf', null, true);
    }

    private function picture(int $shade): UploadedFile
    {
        $image = imagecreatetruecolor(80, 60);
        imagefill($image, 0, 0, imagecolorallocate($image, 90, 120, 60 * $shade));
        $path = tempnam(sys_get_temp_dir(), 'contoh');
        imagepng($image, $path);

        return new UploadedFile($path, 'contoh.png', 'image/png', null, true);
    }

    /** Tarif iuran contoh, privater yang sudah membayar sampai bulan depan, dan tagihan periode berjalan. */
    private function dues(Organization $national, Organization $regional, Organization $chapter, MemberProfile $privater): void
    {
        foreach ([
            [$national, InvoicePurpose::ChapterAnnualDue, null, 100_000, []],
            [$national, InvoicePurpose::RegionalMonthlyDue, $regional->id, 300_000, ['period_unit' => 'bulan']],
            [$chapter, InvoicePurpose::Renewal, null, 50_000, ['is_mandatory' => true, 'effective_from' => '2026-02-01']],
        ] as [$organization, $purpose, $subject, $amount, $extra]) {
            FeeSchedule::query()->firstOrCreate(
                [
                    'organization_id' => $organization->id, 'purpose' => $purpose->value,
                    'subject_organization_id' => $subject, 'effective_from' => $extra['effective_from'] ?? '2026-01-01',
                ],
                $extra + ['amount' => $amount, 'period_unit' => 'tahun'],
            );
        }

        $privater->activeMembership()->whereNull('paid_until')->first()?->update(['paid_until' => now()->addDays(5)->toDateString()]);

        foreach (GenerateDues::TYPES as $type) {
            app(GenerateDues::class)->handle($type);
        }
    }

    private function organization(string $name, string $type, Organization $parent): Organization
    {
        return Organization::query()->firstOrCreate(
            ['name' => $name, 'parent_id' => $parent->id],
            ['type' => $type, 'region' => 'Wilayah Contoh', 'status' => 'aktif'],
        );
    }

    private function account(string $email, string $name): User
    {
        return User::findByEmail($email) ?? User::query()->forceCreate([
            'email' => $email, 'name' => $name, 'password' => self::PASSWORD, 'email_verified_at' => now(),
        ]);
    }

    private function member(User $user, string $type, string $number): MemberProfile
    {
        return $user->memberProfile ?? MemberProfile::query()->forceCreate([
            'user_id' => $user->id, 'full_name' => $user->name, 'member_number' => $number,
            'city' => 'Kota Contoh', 'type' => $type, 'status' => 'aktif', 'joined_at' => '2026-01-15',
        ]);
    }
}
