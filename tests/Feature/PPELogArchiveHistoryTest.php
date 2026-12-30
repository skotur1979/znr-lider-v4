<?php

namespace Tests\Feature;

use App\Filament\Resources\PPELogs\Pages\EditPPELog;
use App\Filament\Resources\PPELogs\Pages\ListPPELogs;
use App\Filament\Resources\PPELogs\Pages\ViewPPELog;
use App\Filament\Resources\PPELogs\RelationManagers\ItemsRelationManager;
use App\Models\PPEItem;
use App\Models\PPELog;
use Filament\Tables\Table;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PPELogArchiveHistoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Zaštita stvarne baze: isključivo SQLite u memoriji.
        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))
            || DB::connection()->getDriverName() !== 'sqlite'
        ) {
            throw new \RuntimeException('Unsafe test database configuration.');
        }

        $database = collect(DB::select('PRAGMA database_list'))->firstWhere('name', 'main');

        if (! $database || $database->file !== '') {
            throw new \RuntimeException('In-memory SQLite database is required.');
        }

        Storage::fake('public');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('role')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('personal_protective_equipment_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('user_last_name');
            $table->string('user_oib');
            $table->string('workplace')->nullable();
            $table->string('organization_unit')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('personal_protective_equipment_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('personal_protective_equipment_log_id');
            $table->unsignedBigInteger('ppe_equipment_id')->nullable();
            $table->string('equipment_name');
            $table->string('standard')->nullable();
            $table->string('size')->nullable();
            $table->integer('duration_months')->nullable();
            $table->date('issue_date')->nullable();
            $table->date('end_date')->nullable();
            $table->date('return_date')->nullable();
            $table->text('signature')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('activity_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->string('module')->nullable();
            $table->string('action')->nullable();
            $table->string('record_type')->nullable();
            $table->unsignedBigInteger('record_id')->nullable();
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->text('url')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamps();
        });

        DB::table('users')->insert([
            ['id' => 1, 'name' => 'Organizacija A', 'role' => 'org_admin'],
            ['id' => 2, 'name' => 'Organizacija B', 'role' => 'org_admin'],
        ]);

        DB::table('personal_protective_equipment_logs')->insert([
            ['id' => 1, 'user_id' => 1, 'user_last_name' => 'Test A', 'user_oib' => '12345678901'],
            ['id' => 2, 'user_id' => 2, 'user_last_name' => 'Test B', 'user_oib' => '12345678902'],
        ]);
    }

    private function item(string $name, array $attributes = []): PPEItem
    {
        $id = DB::table('personal_protective_equipment_items')->insertGetId(array_replace([
            'personal_protective_equipment_log_id' => 1,
            'equipment_name' => $name,
            'standard' => 'EN 388',
            'size' => '10',
            'duration_months' => 12,
            'issue_date' => '2025-01-15',
            'end_date' => today()->subDay()->toDateString(),
            'return_date' => null,
            'signature' => null,
            'deleted_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));

        return PPEItem::withTrashed()->findOrFail($id);
    }

    public function test_archive_restore_and_permanent_delete_preserve_the_existing_lifecycle(): void
    {
        $signature = 'ozo-signatures/archive-test.png';
        Storage::disk('public')->put($signature, 'test signature');

        $item = $this->item('Rukavice', ['signature' => $signature]);
        $id = $item->getKey();
        $log = PPELog::findOrFail(1);
        $issue = $item->issue_date->toDateString();
        $end = $item->end_date->toDateString();

        $item->delete();

        $archived = PPEItem::withTrashed()->findOrFail($id);
        $this->assertTrue($archived->trashed());
        $this->assertSame($issue, $archived->issue_date->toDateString());
        $this->assertSame($end, $archived->end_date->toDateString());
        $this->assertNull($archived->return_date);
        $this->assertSame($signature, $archived->signature);
        $this->assertFalse($log->items()->whereKey($id)->exists());
        Storage::disk('public')->assertExists($signature);

        $archived->restore();

        $this->assertTrue($log->items()->whereKey($id)->exists());
        Storage::disk('public')->assertExists($signature);

        $archived->delete();
        $archived->forceDelete();

        $this->assertFalse(PPEItem::withTrashed()->whereKey($id)->exists());
        Storage::disk('public')->assertMissing($signature);
    }

    public function test_pdf_includes_active_returned_and_archived_issues_but_not_other_logs(): void
    {
        $active = $this->item('Rukavice ponovljeno zaduženje', ['issue_date' => '2026-01-15']);
        $archived = $this->item('Rukavice ponovljeno zaduženje', [
            'issue_date' => '2025-01-15',
            'deleted_at' => now(),
        ]);
        $returned = $this->item('Vraćene cipele', [
            'return_date' => '2025-03-15',
            'end_date' => null,
        ]);
        $this->item('Tuđa oprema', ['personal_protective_equipment_log_id' => 2]);

        $deleted = $this->item('Trajno izbrisana oprema', ['deleted_at' => now()]);
        $deleted->forceDelete();

        // Testira se stvarni PDF loader; autorizacija ostaje u postojećem
        // authorizedRecord(), koji ovdje zamjenjujemo izoliranim zapisom.
        $page = new class extends ViewPPELog
        {
            private PPELog $testRecord;

            protected function authorizedRecord(): PPELog
            {
                return $this->testRecord;
            }

            public function pdfRecordFor(PPELog $record): PPELog
            {
                $this->testRecord = $record;

                return $this->getPdfRecord();
            }
        };

        $record = $page->pdfRecordFor(PPELog::findOrFail(1));

        $this->assertEqualsCanonicalizing(
            [$active->id, $archived->id, $returned->id],
            $record->items->modelKeys()
        );

        $html = view('pdf.ozo-pdf', ['record' => $record])->render();

        $this->assertSame(2, substr_count($html, 'Rukavice ponovljeno zaduženje'));
        $this->assertStringContainsString('15.01.2025.', $html);
        $this->assertStringContainsString('15.01.2026.', $html);
        $this->assertStringContainsString('15.03.2025.', $html);
        $this->assertStringContainsString('Vraćene cipele', $html);
        $this->assertStringNotContainsString('Tuđa oprema', $html);
        $this->assertStringNotContainsString('Trajno izbrisana oprema', $html);

        // Naknadna obična relacija i dalje isključuje arhivirane zapise.
        $this->assertEqualsCanonicalizing(
            [$active->id, $returned->id],
            PPELog::findOrFail(1)->items()->pluck('id')->all()
        );
    }

    public function test_deadline_filters_exclude_archived_and_returned_items_even_in_all_statuses(): void
    {
        $expired = $this->item('Aktivno isteklo');
        $soon = $this->item('Aktivno uskoro', ['end_date' => today()->addDays(30)->toDateString()]);
        $this->item('Arhivirano isteklo', ['deleted_at' => now()]);
        $this->item('Arhivirano uskoro', [
            'deleted_at' => now(),
            'end_date' => today()->addDay()->toDateString(),
        ]);
        $this->item('Vraćeno', ['return_date' => today()->toDateString()]);
        $this->item('Izvan upozorenja', ['end_date' => today()->addDays(31)->toDateString()]);
        $this->item('Bez roka', ['end_date' => null]);

        $manager = new ItemsRelationManager();
        $table = $manager->table(Table::make($manager));

        foreach (['isteklo' => $expired->id, 'uskoro' => $soon->id] as $filter => $expected) {
            $query = PPEItem::withTrashed();
            $table->getFilter($filter)->apply($query, ['isActive' => true]);

            $this->assertSame([$expected], $query->pluck('id')->all());
        }
    }

    public function test_all_ppe_log_pages_use_full_content_width(): void
    {
        foreach ([new ListPPELogs(), new ViewPPELog(), new EditPPELog()] as $page) {
            $this->assertSame('full', $page->getMaxContentWidth());
        }
    }
}
