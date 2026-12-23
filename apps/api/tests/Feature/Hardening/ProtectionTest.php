<?php

namespace Tests\Feature\Hardening;

use App\Modules\Finance\Models\CashReceipt;
use App\Modules\Organization\Documents\Documents;
use App\Modules\Organization\Documents\OrgDocument;
use App\Support\PrivateFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Events\PaidTestCase;

class ProtectionTest extends PaidTestCase
{
    protected function tearDown(): void
    {
        foreach (['cash-receipts', 'documents', 'uji-exif'] as $folder) {
            Storage::disk('local')->deleteDirectory($folder);
        }
        parent::tearDown();
    }

    public function test_gambar_privat_disimpan_tanpa_exif(): void
    {
        $image = imagecreatetruecolor(20, 20);
        ob_start();
        imagejpeg($image);
        $jpeg = (string) ob_get_clean();
        $exif = "Exif\0\0LOKASI-RAHASIA";
        $withExif = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);

        $file = PrivateFiles::store(UploadedFile::fake()->createWithContent('foto.jpg', $withExif), 'uji-exif');
        $stored = Storage::disk($file['disk'])->get($file['path']);

        $this->assertStringNotContainsString('LOKASI-RAHASIA', $stored);
        $this->assertSame(strlen($stored), $file['size_bytes']);
        $this->assertSame(hash('sha256', $withExif), $file['sha256']);
    }

    public function test_foto_nota_yang_sama_tidak_tercatat_dua_kali(): void
    {
        $event = $this->event();
        $this->fund($event);
        $expense = $this->expense($event, $this->treasurer, 1000)->json('data.id');

        $first = $this->upload($this->treasurer, "/expenses/{$expense}/receipts", ['image' => $this->proof(9)])->assertCreated()->json('data.id');
        $this->upload($this->treasurer, "/expenses/{$expense}/receipts", ['image' => $this->proof(9)])->assertOk()->assertJsonPath('data.id', $first);
        $this->assertSame(1, CashReceipt::query()->count());

        $url = $this->get_($this->treasurer, "/cash-receipts/{$first}/url")->json('data.url');
        $path = parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
        $this->get($path)->assertOk();
        // Tanda tangan diubah, dan berkas tanpa tanda tangan.
        $this->get(preg_replace('/signature=\w{8}/', 'signature=00000000', $path))->assertForbidden();
        $this->get(parse_url($url, PHP_URL_PATH))->assertForbidden();
        $this->travel(31)->minutes();
        $this->get($path)->assertForbidden();
    }

    public function test_kiriman_ulang_dokumen_dan_keputusan_tidak_menggandakan(): void
    {
        $file = fn () => $this->proof(11);
        $data = ['type' => 'sk', 'title' => 'SK Uji', 'version' => '1', 'issued_on' => '2026-12-01', 'visibility' => 'pengurus'];
        $first = app(Documents::class)->create($this->head, $this->chapterA, $data, $file());
        $second = app(Documents::class)->create($this->head, $this->chapterA, $data, $file());

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, OrgDocument::query()->count());
        $this->assertNotSame($first->id, app(Documents::class)->create($this->head, $this->chapterA, ['title' => 'SK Lain'] + $data, $file())->id);
    }

    public function test_satu_tahanan_tiket_yang_rusak_tidak_menahan_yang_lain(): void
    {
        $event = $this->approvedPaidEvent();
        $type = $this->ticketType($event);
        $broken = $this->buy($this->buyer(), $event, $type)->assertCreated()->json('data.id');
        $fine = $this->buy($this->buyer(), $event, $type)->assertCreated()->json('data.id');
        DB::unprepared("create function uji_rusak() returns trigger language plpgsql as \$\$ begin raise exception 'rusak'; end \$\$;
            create trigger uji_rusak before update on event_registrations for each row when (old.id = {$broken}) execute function uji_rusak();");
        $this->travel(8)->days();

        $this->artisan('tickets:release-expired')->assertSuccessful();

        $this->assertSame('menunggu_bayar', DB::table('event_registrations')->where('id', $broken)->value('status'));
        $this->assertNotSame('menunggu_bayar', DB::table('event_registrations')->where('id', $fine)->value('status'));
    }

    public function test_ledger_menolak_ubah_dan_hapus_lewat_sql_langsung(): void
    {
        $event = $this->event();
        $this->fund($event);
        $id = DB::table('ledger_entries')->min('id');

        $this->assertRejectedByDatabase('hanya bertambah', fn () => DB::table('ledger_entries')->where('id', $id)->update(['amount' => 1]));
        $this->assertRejectedByDatabase('hanya bertambah', fn () => DB::table('ledger_entries')->where('id', $id)->delete());
    }
}
