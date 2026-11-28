# Sistem Receiving & PO Matching (Laravel + MySQL + SAP B1 Service Layer)

Catatan: file `AppLogistik` (api/sap.py, config.py) tidak terlampir di chat ini, jadi pola Service Layer di bawah memakai pola standar SAP B1. Kalau file itu dilampirkan, endpoint, header, dan penanganan sesi bisa disesuaikan persis.

---

## 1. Struktur Database (Migration)

```php
// database/migrations/2026_11_28_000001_create_receiving_tables.php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Kamus barcode pabrik -> ItemCode SAP
        Schema::create('item_barcodes', function (Blueprint $t) {
            $t->id();
            $t->string('barcode', 100)->unique();
            $t->string('item_code', 50)->index();
            $t->unsignedInteger('pack_qty')->default(1); // 1 scan = berapa pcs (mis. 1 dus = 12)
            $t->string('source', 20)->default('manual'); // manual | oitm | import
            $t->timestamps();
        });

        // Header sesi penerimaan (snapshot PO)
        Schema::create('receivings', function (Blueprint $t) {
            $t->id();
            $t->string('receiving_no', 30)->unique();          // RCV-20261128-0001
            $t->unsignedBigInteger('po_doc_entry')->index();   // OPOR.DocEntry
            $t->unsignedBigInteger('po_doc_num');              // OPOR.DocNum
            $t->string('card_code', 30);
            $t->string('card_name', 150);
            $t->string('num_at_card', 100)->nullable();        // No. surat jalan supplier
            $t->string('warehouse', 20)->nullable();
            $t->enum('status', [
                'scanning', 'pending_approval', 'approved',
                'pushing', 'pushed', 'failed', 'cancelled',
            ])->default('scanning')->index();
            $t->foreignId('created_by')->constrained('users');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamp('approved_at')->nullable();
            $t->text('approval_note')->nullable();
            $t->unsignedBigInteger('sap_doc_entry')->nullable(); // OPDN.DocEntry
            $t->unsignedBigInteger('sap_doc_num')->nullable();   // OPDN.DocNum
            $t->timestamp('pushed_at')->nullable();
            $t->text('push_error')->nullable();
            $t->timestamps();

            // Cegah 2 sesi aktif untuk PO yang sama
            $t->index(['po_doc_entry', 'status']);
        });

        // Detail baris PO (snapshot POR1) + hasil scan
        Schema::create('receiving_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('receiving_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('po_line_num');                // POR1.LineNum (untuk BaseLine)
            $t->string('item_code', 50)->index();
            $t->string('item_name', 200);
            $t->decimal('qty_po', 15, 3);                      // sisa open qty saat ditarik
            $t->decimal('qty_scanned', 15, 3)->default(0);
            $t->string('whs_code', 20)->nullable();
            $t->timestamps();

            $t->unique(['receiving_id', 'po_line_num']);
        });

        // Log setiap scan (audit trail + fitur undo)
        Schema::create('scan_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('receiving_id')->constrained()->cascadeOnDelete();
            $t->foreignId('receiving_line_id')->nullable()->constrained('receiving_lines')->nullOnDelete();
            $t->string('barcode', 100);
            $t->string('item_code', 50)->nullable();
            $t->decimal('qty', 15, 3)->default(1);
            $t->enum('result', ['ok', 'over', 'unknown_barcode', 'not_in_po']);
            $t->foreignId('user_id')->constrained('users');
            $t->timestamp('scanned_at')->useCurrent();
            $t->timestamp('undone_at')->nullable();
            $t->index(['receiving_id', 'scanned_at']);
        });

        // Log request SAP (debug & audit)
        Schema::create('sap_sync_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('receiving_id')->nullable()->constrained()->nullOnDelete();
            $t->string('action', 30);          // pull_po | push_grpo
            $t->unsignedSmallInteger('http_status')->nullable();
            $t->longText('request_body')->nullable();
            $t->longText('response_body')->nullable();
            $t->timestamps();
        });

        // Role sederhana: operator | supervisor | admin
        Schema::table('users', function (Blueprint $t) {
            $t->string('role', 20)->default('operator');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sap_sync_logs');
        Schema::dropIfExists('scan_logs');
        Schema::dropIfExists('receiving_lines');
        Schema::dropIfExists('receivings');
        Schema::dropIfExists('item_barcodes');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('role'));
    }
};
```

Catatan desain:
- `receiving_lines` adalah snapshot PO, jadi hasil scan tetap konsisten walau PO di SAP berubah di tengah proses. Saat push, revalidasi ke SAP.
- Barang yang tidak ada di PO tidak dibuat sebagai line. Scan-nya dicatat di `scan_logs` dengan `result = not_in_po` dan ditampilkan sebagai baris merah virtual di UI.
- Status baris (hijau/kuning/merah) dihitung dari `qty_scanned` vs `qty_po`, tidak disimpan di kolom.

---

## 2. Konfigurasi

```php
// config/sap.php
return [
    'base_url'   => env('SAP_SL_URL', 'https://sap-server:50000/b1s/v1'),
    'company_db' => env('SAP_COMPANY_DB'),
    'username'   => env('SAP_USER'),
    'password'   => env('SAP_PASSWORD'),
    'verify_ssl' => env('SAP_VERIFY_SSL', false), // Service Layer biasanya self-signed
    'timeout'    => 30,
];
```

```env
SAP_SL_URL=https://192.168.x.x:50000/b1s/v1
SAP_COMPANY_DB=SBO_PRODUKSI
SAP_USER=manager
SAP_PASSWORD=********
SAP_VERIFY_SSL=false
```

---

## 3. Service Integrasi SAP B1 Service Layer

```php
// app/Services/SapServiceLayer.php
namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class SapServiceLayer
{
    private const SESSION_KEY = 'sap_sl_session';

    /** Login dan cache cookie sesi (timeout SL default 30 menit, kita simpan 25). */
    private function login(): array
    {
        $res = Http::withOptions(['verify' => config('sap.verify_ssl')])
            ->timeout(config('sap.timeout'))
            ->post(config('sap.base_url') . '/Login', [
                'CompanyDB' => config('sap.company_db'),
                'UserName'  => config('sap.username'),
                'Password'  => config('sap.password'),
            ]);

        if (! $res->successful()) {
            throw new RuntimeException('Login SAP gagal: ' . $res->body());
        }

        $cookies = [
            'B1SESSION' => $res->json('SessionId'),
        ];
        // ROUTEID dibutuhkan jika SL di belakang load balancer
        foreach ($res->cookies() as $c) {
            if ($c->getName() === 'ROUTEID') {
                $cookies['ROUTEID'] = $c->getValue();
            }
        }

        Cache::put(self::SESSION_KEY, $cookies, now()->addMinutes(25));
        return $cookies;
    }

    private function client(): PendingRequest
    {
        $cookies = Cache::get(self::SESSION_KEY) ?? $this->login();
        $domain  = parse_url(config('sap.base_url'), PHP_URL_HOST);

        return Http::withOptions(['verify' => config('sap.verify_ssl')])
            ->withCookies($cookies, $domain)
            ->timeout(config('sap.timeout'))
            ->acceptJson()
            ->baseUrl(config('sap.base_url'));
    }

    /** Request dengan auto re-login jika sesi expired (401). */
    private function send(string $method, string $uri, array $options = []): Response
    {
        $res = $this->client()->send($method, $uri, $options);

        if ($res->status() === 401) {
            Cache::forget(self::SESSION_KEY);
            $res = $this->client()->send($method, $uri, $options);
        }
        return $res;
    }

    /**
     * Tarik Open PO berdasarkan DocNum atau CardCode.
     * Hanya baris yang masih open (LineStatus bost_Open) dengan RemainingOpenQuantity > 0.
     */
    public function getOpenPurchaseOrders(?int $docNum = null, ?string $cardCode = null): array
    {
        $filter = ["DocumentStatus eq 'bost_Open'"];
        if ($docNum)   $filter[] = "DocNum eq {$docNum}";
        if ($cardCode) $filter[] = "CardCode eq '" . str_replace("'", "''", $cardCode) . "'";

        $res = $this->send('GET', '/PurchaseOrders', [
            'query' => [
                '$filter' => implode(' and ', $filter),
                '$select' => 'DocEntry,DocNum,CardCode,CardName,DocDate,DocDueDate,DocumentLines',
                '$orderby' => 'DocDate desc',
            ],
            'headers' => ['Prefer' => 'odata.maxpagesize=50'],
        ]);

        if (! $res->successful()) {
            throw new RuntimeException('Gagal tarik PO: ' . $res->body());
        }
        return $res->json('value') ?? [];
    }

    public function getPurchaseOrder(int $docEntry): array
    {
        $res = $this->send('GET', "/PurchaseOrders({$docEntry})");
        if (! $res->successful()) {
            throw new RuntimeException('PO tidak ditemukan: ' . $res->body());
        }
        return $res->json();
    }

    /** Buat GRPO (OPDN/PDN1) yang di-base-ref ke PO. */
    public function createGoodsReceiptPO(array $payload): array
    {
        $res = $this->send('POST', '/PurchaseDeliveryNotes', ['json' => $payload]);

        if (! $res->successful()) {
            $msg = $res->json('error.message.value') ?? $res->body();
            throw new SapPushException($msg, $res->status(), $payload, $res->body());
        }
        return $res->json(); // berisi DocEntry & DocNum
    }
}

class SapPushException extends RuntimeException
{
    public function __construct(
        string $message,
        public int $httpStatus = 0,
        public array $requestPayload = [],
        public string $responseBody = '',
    ) {
        parent::__construct($message);
    }
}
```

Alternatif tarik PO via SQL (read-only, lebih cepat untuk list besar): buat koneksi kedua `sqlsrv` atau `odbc` (HANA) di `config/database.php` dan jalankan:

```sql
SELECT T0.DocEntry, T0.DocNum, T0.CardCode, T0.CardName,
       T1.LineNum, T1.ItemCode, T1.Dscription, T1.OpenQty, T1.WhsCode
FROM OPOR T0 JOIN POR1 T1 ON T1.DocEntry = T0.DocEntry
WHERE T0.DocStatus = 'O' AND T1.LineStatus = 'O' AND T0.DocNum = ?
```

Tulis ke SAP tetap lewat Service Layer, jangan insert langsung ke tabel SAP.

---

## 4. Service Alur Receiving

```php
// app/Services/ReceivingService.php
namespace App\Services;

use App\Models\{ItemBarcode, Receiving, ReceivingLine, ScanLog, SapSyncLog};
use Illuminate\Support\Facades\DB;

class ReceivingService
{
    public function __construct(private SapServiceLayer $sap) {}

    /** Mulai sesi dari PO: snapshot header + baris open. */
    public function startFromPo(int $docEntry, int $userId, ?string $numAtCard = null): Receiving
    {
        $existing = Receiving::where('po_doc_entry', $docEntry)
            ->whereIn('status', ['scanning', 'pending_approval', 'approved', 'pushing'])
            ->first();
        if ($existing) {
            return $existing; // lanjutkan sesi yang masih aktif
        }

        $po = $this->sap->getPurchaseOrder($docEntry);

        return DB::transaction(function () use ($po, $userId, $numAtCard) {
            $rcv = Receiving::create([
                'receiving_no' => $this->nextNumber(),
                'po_doc_entry' => $po['DocEntry'],
                'po_doc_num'   => $po['DocNum'],
                'card_code'    => $po['CardCode'],
                'card_name'    => $po['CardName'],
                'num_at_card'  => $numAtCard,
                'created_by'   => $userId,
            ]);

            foreach ($po['DocumentLines'] as $l) {
                if (($l['LineStatus'] ?? '') !== 'bost_Open') continue;
                $open = (float) ($l['RemainingOpenQuantity'] ?? $l['Quantity']);
                if ($open <= 0) continue;

                $rcv->lines()->create([
                    'po_line_num' => $l['LineNum'],
                    'item_code'   => $l['ItemCode'],
                    'item_name'   => $l['ItemDescription'],
                    'qty_po'      => $open,
                    'whs_code'    => $l['WarehouseCode'] ?? null,
                ]);
            }
            return $rcv;
        });
    }

    /** Proses 1x scan. Return payload untuk UI. */
    public function scan(Receiving $rcv, string $barcode, int $userId): array
    {
        abort_unless($rcv->status === 'scanning', 422, 'Sesi sudah tidak dalam mode scan.');
        $barcode = trim($barcode);

        return DB::transaction(function () use ($rcv, $barcode, $userId) {
            $map = ItemBarcode::where('barcode', $barcode)->first();

            if (! $map) {
                $this->log($rcv, null, $barcode, null, 0, 'unknown_barcode', $userId);
                return ['result' => 'unknown_barcode', 'sound' => 'error',
                        'message' => "Barcode {$barcode} belum terdaftar."];
            }

            $line = ReceivingLine::where('receiving_id', $rcv->id)
                ->where('item_code', $map->item_code)
                ->lockForUpdate()
                ->first();

            if (! $line) {
                $this->log($rcv, null, $barcode, $map->item_code, $map->pack_qty, 'not_in_po', $userId);
                return ['result' => 'not_in_po', 'sound' => 'error',
                        'item_code' => $map->item_code,
                        'message' => "{$map->item_code} tidak ada di PO ini."];
            }

            $line->qty_scanned += $map->pack_qty;
            $line->save();

            $over = $line->qty_scanned > $line->qty_po;
            $this->log($rcv, $line, $barcode, $line->item_code, $map->pack_qty,
                       $over ? 'over' : 'ok', $userId);

            return [
                'result'  => $over ? 'over' : 'ok',
                'sound'   => $over ? 'error' : 'ok',
                'line_id' => $line->id,
                'message' => $over ? "Qty lebih dari PO: {$line->item_code}" : null,
            ];
        });
    }

    /** Undo scan terakhir yang belum di-undo. */
    public function undoLast(Receiving $rcv): ?ScanLog
    {
        abort_unless($rcv->status === 'scanning', 422);

        return DB::transaction(function () use ($rcv) {
            $log = ScanLog::where('receiving_id', $rcv->id)
                ->whereNull('undone_at')->latest('id')->lockForUpdate()->first();
            if (! $log) return null;

            if ($log->receiving_line_id && in_array($log->result, ['ok', 'over'])) {
                ReceivingLine::whereKey($log->receiving_line_id)
                    ->decrement('qty_scanned', $log->qty);
            }
            $log->update(['undone_at' => now()]);
            return $log;
        });
    }

    /** Ringkasan status seluruh baris (untuk UI & validasi push). */
    public function summary(Receiving $rcv): array
    {
        $lines = $rcv->lines()->orderBy('po_line_num')->get()->map(function ($l) {
            $status = match (true) {
                $l->qty_scanned > $l->qty_po  => 'over',     // merah
                $l->qty_scanned == $l->qty_po => 'match',    // hijau
                default                       => 'partial',  // kuning
            };
            return $l->toArray() + ['status' => $status];
        });

        // Scan tak dikenal / bukan PO (baris merah virtual)
        $rejected = ScanLog::where('receiving_id', $rcv->id)
            ->whereNull('undone_at')
            ->whereIn('result', ['unknown_barcode', 'not_in_po'])
            ->selectRaw('barcode, item_code, result, COUNT(*) as scans')
            ->groupBy('barcode', 'item_code', 'result')->get();

        $allMatch = $lines->every(fn ($l) => $l['status'] === 'match') && $rejected->isEmpty();

        return [
            'lines'     => $lines,
            'rejected'  => $rejected,
            'all_match' => $allMatch,
            'any_scan'  => $lines->sum('qty_scanned') > 0,
        ];
    }

    /** Submit untuk approval jika ada selisih. */
    public function requestApproval(Receiving $rcv): void
    {
        $s = $this->summary($rcv);
        abort_if($s['all_match'], 422, 'Tidak ada selisih, langsung push saja.');
        abort_unless($s['any_scan'], 422, 'Belum ada barang yang discan.');
        $rcv->update(['status' => 'pending_approval']);
    }

    public function approve(Receiving $rcv, int $supervisorId, string $note): void
    {
        abort_unless($rcv->status === 'pending_approval', 422);
        $rcv->update([
            'status' => 'approved', 'approved_by' => $supervisorId,
            'approved_at' => now(), 'approval_note' => $note,
        ]);
    }

    /** Push GRPO ke SAP. Hanya qty yang benar-benar diterima (maks qty PO). */
    public function pushToSap(Receiving $rcv): Receiving
    {
        // Lock status agar tidak double push (klik ganda)
        $locked = DB::transaction(function () use ($rcv) {
            $r = Receiving::whereKey($rcv->id)->lockForUpdate()->first();
            $s = $this->summary($r);

            $ready = ($r->status === 'scanning' && $s['all_match'])
                  || in_array($r->status, ['approved', 'failed']);
            abort_unless($ready, 422, 'Belum memenuhi syarat push (selisih butuh approval).');

            $r->update(['status' => 'pushing', 'push_error' => null]);
            return $r;
        });

        $lines = [];
        foreach ($locked->lines as $l) {
            $qty = min((float) $l->qty_scanned, (float) $l->qty_po); // over tidak ikut
            if ($qty <= 0) continue;
            $lines[] = [
                'BaseType'      => 22,                 // 22 = Purchase Order
                'BaseEntry'     => $locked->po_doc_entry,
                'BaseLine'      => $l->po_line_num,
                'Quantity'      => $qty,
                'WarehouseCode' => $l->whs_code,
            ];
        }

        $payload = [
            'CardCode'      => $locked->card_code,
            'DocDate'       => now()->toDateString(),
            'NumAtCard'     => $locked->num_at_card,
            'Comments'      => "Receiving {$locked->receiving_no}"
                             . ($locked->approval_note ? " | Approval: {$locked->approval_note}" : ''),
            'DocumentLines' => $lines,
        ];

        try {
            $res = $this->sap->createGoodsReceiptPO($payload);

            SapSyncLog::create([
                'receiving_id' => $locked->id, 'action' => 'push_grpo', 'http_status' => 201,
                'request_body' => json_encode($payload), 'response_body' => json_encode($res),
            ]);
            $locked->update([
                'status' => 'pushed', 'sap_doc_entry' => $res['DocEntry'],
                'sap_doc_num' => $res['DocNum'], 'pushed_at' => now(),
            ]);
        } catch (SapPushException $e) {
            SapSyncLog::create([
                'receiving_id' => $locked->id, 'action' => 'push_grpo',
                'http_status' => $e->httpStatus,
                'request_body' => json_encode($e->requestPayload), 'response_body' => $e->responseBody,
            ]);
            $locked->update(['status' => 'failed', 'push_error' => $e->getMessage()]);
        }
        return $locked->fresh();
    }

    private function log($rcv, $line, $barcode, $itemCode, $qty, $result, $userId): void
    {
        ScanLog::create([
            'receiving_id' => $rcv->id, 'receiving_line_id' => $line?->id,
            'barcode' => $barcode, 'item_code' => $itemCode,
            'qty' => $qty, 'result' => $result, 'user_id' => $userId,
        ]);
    }

    private function nextNumber(): string
    {
        $prefix = 'RCV-' . now()->format('Ymd') . '-';
        $n = Receiving::where('receiving_no', 'like', $prefix . '%')->count() + 1;
        return $prefix . str_pad($n, 4, '0', STR_PAD_LEFT);
    }
}
```

Catatan: pada `pushToSap`, status `failed` bisa di-retry (tombol "Coba lagi"). Karena status dikunci `pushing` sebelum request, klik ganda tidak membuat GRPO ganda. Jika request timeout tapi GRPO sebenarnya sudah terbentuk di SAP, cek dulu GRPO dengan `Comments` berisi `receiving_no` sebelum retry.

---

## 5. Route & Controller

```php
// routes/web.php
use App\Http\Controllers\ReceivingController;

Route::middleware('auth')->prefix('receiving')->name('receiving.')->group(function () {
    Route::get('/', [ReceivingController::class, 'index'])->name('index');           // cari PO
    Route::get('/po-search', [ReceivingController::class, 'poSearch'])->name('po-search');
    Route::post('/start', [ReceivingController::class, 'start'])->name('start');
    Route::get('/{receiving}', [ReceivingController::class, 'show'])->name('show');  // layar scan
    Route::get('/{receiving}/summary', [ReceivingController::class, 'summary'])->name('summary');
    Route::post('/{receiving}/scan', [ReceivingController::class, 'scan'])->name('scan');
    Route::post('/{receiving}/undo', [ReceivingController::class, 'undo'])->name('undo');
    Route::post('/{receiving}/request-approval', [ReceivingController::class, 'requestApproval'])->name('request-approval');
    Route::post('/{receiving}/push', [ReceivingController::class, 'push'])->name('push');

    Route::middleware('can:approve-receiving')->group(function () {
        Route::post('/{receiving}/approve', [ReceivingController::class, 'approve'])->name('approve');
    });
});
```

```php
// app/Providers/AppServiceProvider.php  (boot)
Gate::define('approve-receiving', fn ($u) => in_array($u->role, ['supervisor', 'admin']));
```

```php
// app/Http/Controllers/ReceivingController.php
namespace App\Http\Controllers;

use App\Models\Receiving;
use App\Services\{ReceivingService, SapServiceLayer};
use Illuminate\Http\Request;

class ReceivingController extends Controller
{
    public function __construct(private ReceivingService $svc, private SapServiceLayer $sap) {}

    public function index() { return view('receiving.index'); }

    public function poSearch(Request $r)
    {
        $r->validate(['po_number' => 'nullable|integer', 'card_code' => 'nullable|string']);
        $pos = $this->sap->getOpenPurchaseOrders($r->integer('po_number') ?: null, $r->card_code);
        return response()->json(collect($pos)->map(fn ($p) => [
            'DocEntry' => $p['DocEntry'], 'DocNum' => $p['DocNum'],
            'CardName' => $p['CardName'], 'DocDate' => $p['DocDate'],
        ]));
    }

    public function start(Request $r)
    {
        $data = $r->validate(['doc_entry' => 'required|integer', 'num_at_card' => 'nullable|string|max:100']);
        $rcv = $this->svc->startFromPo($data['doc_entry'], $r->user()->id, $data['num_at_card'] ?? null);
        return redirect()->route('receiving.show', $rcv);
    }

    public function show(Receiving $receiving) { return view('receiving.scan', ['rcv' => $receiving]); }

    public function summary(Receiving $receiving) { return response()->json($this->svc->summary($receiving)); }

    public function scan(Request $r, Receiving $receiving)
    {
        $r->validate(['barcode' => 'required|string|max:100']);
        $res = $this->svc->scan($receiving, $r->barcode, $r->user()->id);
        return response()->json($res + ['summary' => $this->svc->summary($receiving)]);
    }

    public function undo(Receiving $receiving)
    {
        $this->svc->undoLast($receiving);
        return response()->json(['summary' => $this->svc->summary($receiving)]);
    }

    public function requestApproval(Receiving $receiving)
    {
        $this->svc->requestApproval($receiving);
        return back()->with('ok', 'Diajukan ke Supervisor.');
    }

    public function approve(Request $r, Receiving $receiving)
    {
        $data = $r->validate(['note' => 'required|string|max:500']);
        $this->svc->approve($receiving, $r->user()->id, $data['note']);
        return back()->with('ok', 'Disetujui.');
    }

    public function push(Receiving $receiving)
    {
        $rcv = $this->svc->pushToSap($receiving);
        return back()->with(
            $rcv->status === 'pushed' ? 'ok' : 'error',
            $rcv->status === 'pushed' ? "GRPO #{$rcv->sap_doc_num} terbentuk di SAP." : "Gagal push: {$rcv->push_error}"
        );
    }
}
```

Model minimal (`Receiving`, `ReceivingLine`, `ScanLog`, `ItemBarcode`, `SapSyncLog`): isi `$guarded = []` dan relasi `Receiving::lines()` (`hasMany`), `ReceivingLine::receiving()` (`belongsTo`).

---

## 6. UI Kasir Scan (Blade + JS)

```blade
{{-- resources/views/receiving/scan.blade.php --}}
@extends('layouts.app')
@section('content')
<div class="max-w-6xl mx-auto p-4" x-data>
  <div class="flex justify-between items-start mb-3">
    <div>
      <h1 class="text-xl font-bold">{{ $rcv->receiving_no }} · PO {{ $rcv->po_doc_num }}</h1>
      <p class="text-gray-600">{{ $rcv->card_name }} · Status: <b>{{ $rcv->status }}</b></p>
    </div>
    <div class="text-right text-3xl font-mono" id="progress">0 / 0</div>
  </div>

  @if($rcv->status === 'scanning')
  <input id="scan" type="text" autofocus autocomplete="off"
         placeholder="Scan barcode lalu Enter…"
         class="w-full text-2xl p-4 border-4 border-blue-500 rounded-lg mb-2">
  <div id="flash" class="h-10 text-lg font-semibold mb-2"></div>
  @endif

  <table class="w-full border text-lg">
    <thead class="bg-gray-100"><tr>
      <th class="p-2 text-left">Item</th><th>Qty PO</th><th>Scan</th><th>Selisih</th>
    </tr></thead>
    <tbody id="lines"></tbody>
  </table>

  <div id="rejected" class="mt-3"></div>

  <div class="mt-4 flex gap-2">
    @if($rcv->status === 'scanning')
      <button id="btn-undo" class="px-4 py-2 bg-gray-500 text-white rounded">Undo scan terakhir</button>
      <form method="POST" action="{{ route('receiving.push', $rcv) }}">@csrf
        <button id="btn-push" disabled class="px-4 py-2 bg-green-600 text-white rounded disabled:opacity-40">Push ke SAP (GRPO)</button>
      </form>
      <form method="POST" action="{{ route('receiving.request-approval', $rcv) }}">@csrf
        <button id="btn-approval" class="px-4 py-2 bg-yellow-500 text-white rounded">Ajukan Approval (ada selisih)</button>
      </form>
    @endif

    @if($rcv->status === 'pending_approval')
      @can('approve-receiving')
      <form method="POST" action="{{ route('receiving.approve', $rcv) }}" class="flex gap-2">@csrf
        <input name="note" required placeholder="Catatan approval / alasan selisih" class="border p-2 rounded w-96">
        <button class="px-4 py-2 bg-blue-600 text-white rounded">Setujui Partial Receiving</button>
      </form>
      @else <span class="text-yellow-700">Menunggu Supervisor…</span> @endcan
    @endif

    @if(in_array($rcv->status, ['approved','failed']))
      <form method="POST" action="{{ route('receiving.push', $rcv) }}">@csrf
        <button class="px-4 py-2 bg-green-600 text-white rounded">
          {{ $rcv->status === 'failed' ? 'Coba Push Lagi' : 'Push ke SAP' }}</button>
      </form>
    @endif
  </div>

  @if(session('ok'))<p class="mt-3 text-green-700">{{ session('ok') }}</p>@endif
  @if(session('error'))<p class="mt-3 text-red-700">{{ session('error') }}</p>@endif
</div>

<script>
const URLS = {
  scan: @json(route('receiving.scan', $rcv)),
  undo: @json(route('receiving.undo', $rcv)),
  summary: @json(route('receiving.summary', $rcv)),
};
const CSRF = document.querySelector('meta[name=csrf-token]').content;
const COLORS = { match: 'bg-green-200', partial: 'bg-yellow-200', over: 'bg-red-300' };

// --- Suara via WebAudio (tanpa file audio) ---
const AC = new (window.AudioContext || window.webkitAudioContext)();
function beep(freq, dur, type = 'sine', when = 0) {
  const o = AC.createOscillator(), g = AC.createGain();
  o.type = type; o.frequency.value = freq; o.connect(g); g.connect(AC.destination);
  g.gain.setValueAtTime(0.3, AC.currentTime + when);
  o.start(AC.currentTime + when); o.stop(AC.currentTime + when + dur);
}
const sounds = {
  ok:    () => { beep(1200, 0.12); beep(1600, 0.15, 'sine', 0.1); },       // ding
  error: () => { beep(200, 0.25, 'sawtooth'); beep(200, 0.25, 'sawtooth', 0.3); } // tetot
};

function render(s) {
  const tb = document.getElementById('lines');
  tb.innerHTML = s.lines.map(l => {
    const diff = (l.qty_scanned - l.qty_po);
    return `<tr id="line-${l.id}" class="${COLORS[l.status]}">
      <td class="p-2"><b>${l.item_code}</b><br><small>${l.item_name}</small></td>
      <td class="text-center">${+l.qty_po}</td>
      <td class="text-center font-bold">${+l.qty_scanned}</td>
      <td class="text-center">${diff > 0 ? '+' + diff : diff}</td></tr>`;
  }).join('');

  document.getElementById('rejected').innerHTML = s.rejected.map(r =>
    `<div class="bg-red-300 p-2 mb-1 rounded">⚠ ${r.result === 'unknown_barcode'
      ? 'Barcode tidak terdaftar' : 'Bukan item PO: ' + r.item_code}
      — <code>${r.barcode}</code> (${r.scans}x)</div>`).join('');

  const done = s.lines.reduce((a, l) => a + Math.min(+l.qty_scanned, +l.qty_po), 0);
  const total = s.lines.reduce((a, l) => a + +l.qty_po, 0);
  document.getElementById('progress').textContent = `${done} / ${total}`;

  const push = document.getElementById('btn-push');
  if (push) push.disabled = !s.all_match;
  const ap = document.getElementById('btn-approval');
  if (ap) ap.disabled = s.all_match || !s.any_scan;
}

async function post(url, body = {}) {
  const r = await fetch(url, { method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json' },
    body: JSON.stringify(body) });
  return r.json();
}

const input = document.getElementById('scan');
let busy = false;
if (input) {
  input.addEventListener('keydown', async e => {
    if (e.key !== 'Enter') return;
    e.preventDefault();
    const code = input.value.trim(); input.value = '';
    if (!code || busy) return;
    busy = true; AC.resume();
    try {
      const res = await post(URLS.scan, { barcode: code });
      sounds[res.sound]?.();
      render(res.summary);
      const f = document.getElementById('flash');
      f.textContent = res.message || '';
      f.className = 'h-10 text-lg font-semibold mb-2 ' + (res.sound === 'ok' ? 'text-green-700' : 'text-red-700');
      if (res.line_id) document.getElementById('line-' + res.line_id)
        ?.scrollIntoView({ block: 'nearest' });
    } finally { busy = false; input.focus(); }
  });
  // fokus selalu kembali ke input (scanner USB/Bluetooth)
  document.addEventListener('click', () => input.focus());
  document.getElementById('btn-undo')?.addEventListener('click', async () => {
    render((await post(URLS.undo)).summary); input.focus();
  });
}

fetch(URLS.summary).then(r => r.json()).then(render);
</script>
@endsection
```

Pastikan layout punya `<meta name="csrf-token" content="{{ csrf_token() }}">`. Browser mewajibkan interaksi user sebelum audio boleh bunyi; klik atau scan pertama sudah cukup lewat `AC.resume()`.

---

## 7. Catatan Penting & Langkah Lanjut

1. **Qty barcode dus vs pcs**: `item_barcodes.pack_qty` menangani kasus 1 scan dus = N pcs. Isi 1 untuk eceran.
2. **Barcode baru**: tambah halaman admin untuk memetakan barcode `unknown_barcode` ke `ItemCode` (bisa ditawarkan langsung dari baris merah). Seed awal bisa dari `OITM.CodeBars` (dan tabel `OBCD` jika memakai multi-barcode).
3. **Batch/Serial**: jika item memakai batch atau serial di SAP, payload `DocumentLines` perlu `BatchNumbers` atau `SerialNumbers`. Belum tercakup di sini.
4. **Over qty**: qty lebih dari PO tidak ikut ke GRPO (dipotong `min()`), sehingga selalu ada jejak di Berita Acara.
5. **Berita Acara Selisih**: buat view cetak dari `summary()` (baris partial/over/rejected) memakai `barryvdh/laravel-dompdf`.
6. **Keamanan**: simpan kredensial SAP hanya di `.env`, batasi akun SAP khusus integrasi (hak GRPO dan baca PO saja), jalankan Laravel di jaringan internal yang bisa menjangkau port 50000.
7. **Pengujian**: coba dulu di company DB test SAP. Pastikan `BaseType=22` dan `BaseLine` cocok dengan `LineNum` PO sebelum go-live.

Urutan pengerjaan yang disarankan: (1) migration + model, (2) SapServiceLayer + tes tarik PO, (3) halaman cari PO dan mulai sesi, (4) layar scan, (5) push GRPO ke SAP test, (6) approval dan Berita Acara.
