<?php

namespace Tests\Feature;

use App\Models\IsoContentChecklist;
use App\Models\IsoContentForm;
use App\Models\IsoContentKpi;
use App\Models\IsoContentRisk;
use App\Models\IsoContentWorkflow;
use App\Models\IsoOverlay;
use App\Models\IsoOverlayItem;
use App\Services\IsoContent\DefaultContentImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IsoContentImportTest extends TestCase
{
    use RefreshDatabase;

    private DefaultContentImportService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = app(DefaultContentImportService::class);
    }

    public function test_import_all_is_idempotent(): void
    {
        $first  = $this->svc->importAll();
        $second = $this->svc->importAll();

        $this->assertSame(IsoContentWorkflow::count(),  $first->workflows->created);
        $this->assertSame(IsoContentChecklist::count(), $first->checklists->created);
        $this->assertSame(IsoContentKpi::count(),       $first->kpis->created);
        $this->assertSame(IsoContentRisk::count(),      $first->risks->created);
        $this->assertSame(IsoContentForm::count(),      $first->forms->created);

        $this->assertNotNull(IsoOverlay::where('code', 'default_iso_pack')->first());
    }

    public function test_default_overlay_references_library_items(): void
    {
        $this->svc->importAll();
        $overlay = IsoOverlay::where('code', 'default_iso_pack')->first();
        $this->assertNotNull($overlay);

        $draft = $overlay->draftVersion() ?? $overlay->versions()->latest()->first();
        $this->assertGreaterThan(0, $draft->items()->where('ref_source', 'library')->count());
    }

    public function test_workflow_states_and_transitions_are_consistent(): void
    {
        $this->svc->importWorkflows();
        foreach (IsoContentWorkflow::all() as $w) {
            $stateKeys = array_column($w->states, 'key');
            foreach ($w->transitions as $t) {
                $this->assertContains($t['from'], $stateKeys);
                $this->assertContains($t['to'],   $stateKeys);
            }
            $initials = array_filter($w->states, fn($s) => ($s['kind'] ?? null) === 'initial');
            $this->assertCount(1, $initials, "Workflow {$w->technical_key} must have exactly one initial state");
        }
    }

    public function test_kpi_formulas_are_safe(): void
    {
        $this->svc->importKpis();
        foreach (IsoContentKpi::all() as $kpi) {
            $this->assertDoesNotMatchRegularExpression('/exec|eval|system|shell/i', $kpi->formula);
        }
    }

    public function test_localisation_keys_present(): void
    {
        $this->svc->importAll();
        foreach (IsoContentWorkflow::all() as $m) {
            $this->assertArrayHasKey('en', $m->name, "Workflow {$m->technical_key} missing English name");
        }
        foreach (IsoContentKpi::all() as $m) {
            $this->assertArrayHasKey('en', $m->name);
        }
    }

    public function test_reimport_preserves_custom_library_and_overlay_state_and_reports_conflicts(): void
    {
        $this->svc->importAll();

        $workflow = IsoContentWorkflow::where('technical_key', 'document_review')->firstOrFail();
        $workflow->name = ['en' => 'Customer workflow wording'];
        $workflow->save();

        $overlay = IsoOverlay::where('code', 'default_iso_pack')->firstOrFail();
        $draft = $overlay->draftVersion();
        $linkedItem = $draft->items()->where('type', 'workflow')->where('key', 'document_review')->firstOrFail();
        $linkedItem->fill([
            'label' => ['en' => 'Customer overlay label'],
            'sort_order' => 77,
            'data' => ['customer_setting' => 'keep-me'],
        ])->save();
        $linkedItemId = $linkedItem->id;

        // A missing default link represents an intentional customer selection.
        $omittedItem = $draft->items()->where('type', 'workflow')->where('key', 'audit_workflow')->firstOrFail();
        $omittedItem->delete();
        $customItem = IsoOverlayItem::create([
            'version_id' => $draft->id,
            'type' => 'module',
            'key' => 'customer_selected_module',
            'label' => ['en' => 'Customer module'],
            'sort_order' => 91,
            'data' => ['source' => 'customer'],
        ]);

        $report = $this->svc->importAll();

        $this->assertSame(['en' => 'Customer workflow wording'], $workflow->fresh()->name);
        $this->assertContains('document_review', $report->workflows->preservedKeys);
        $workflowConflict = collect($report->workflows->conflictDetails)->firstWhere('technical_key', 'document_review');
        $this->assertSame('preserved', $workflowConflict['action']);

        $linkedItem->refresh();
        $this->assertSame($linkedItemId, $linkedItem->id);
        $this->assertSame(['en' => 'Customer overlay label'], $linkedItem->label);
        $this->assertSame(77, $linkedItem->sort_order);
        $this->assertSame(['customer_setting' => 'keep-me'], $linkedItem->data);
        $this->assertDatabaseMissing('iso_overlay_items', ['id' => $omittedItem->id]);
        $this->assertDatabaseHas('iso_overlay_items', ['id' => $customItem->id, 'key' => 'customer_selected_module']);
        $this->assertContains('preserved_selection_not_linked', array_column($report->overlaySync['conflicts'], 'action'));

        // A preserve-only import has no batch mutations; rolling it back must
        // not touch the customizations or rows it merely reported as conflicts.
        $conflicts = $this->svc->rollbackImport($report);
        $this->assertSame([], $conflicts);
        $this->assertSame(['en' => 'Customer workflow wording'], $workflow->fresh()->name);
        $this->assertDatabaseHas('iso_overlay_items', ['id' => $customItem->id]);
    }

    public function test_batch_rollback_restores_only_its_updates_and_keeps_later_user_edits(): void
    {
        $this->svc->importAll();

        $documentReview = IsoContentWorkflow::where('technical_key', 'document_review')->firstOrFail();
        $documentReview->name = ['en' => 'Original customer document review'];
        $documentReview->save();
        $auditWorkflow = IsoContentWorkflow::where('technical_key', 'audit_workflow')->firstOrFail();
        $auditWorkflow->name = ['en' => 'Original customer audit workflow'];
        $auditWorkflow->save();
        $untouched = IsoContentWorkflow::where('technical_key', 'corrective_action')->firstOrFail();
        $untouchedBefore = $untouched->getAttributes();

        $batch = $this->svc->importAll(null, false, true);
        $this->assertSame(2, $batch->workflows->updated);
        $this->assertSame($batch->batchId, $batch->workflows->batchId);
        $this->assertSame('Document Review & Approval', $documentReview->fresh()->name['en']);

        $documentReview->refresh();
        $documentReview->name = ['en' => 'Later legitimate user edit'];
        $documentReview->save();

        $conflicts = $this->svc->rollbackImport($batch);

        $this->assertContains([
            'module' => 'workflows',
            'technical_key' => 'document_review',
            'reason' => 'record_changed_after_import',
        ], $conflicts);
        $this->assertSame(['en' => 'Later legitimate user edit'], $documentReview->fresh()->name);
        $this->assertSame(['en' => 'Original customer audit workflow'], $auditWorkflow->fresh()->name);
        $this->assertSame($untouchedBefore, $untouched->fresh()->getAttributes());
    }

    public function test_batch_rollback_does_not_delete_a_created_library_record_that_is_now_referenced(): void
    {
        $batch = $this->svc->importAll();
        $workflow = IsoContentWorkflow::where('technical_key', 'document_review')->firstOrFail();
        $overlay = IsoOverlay::where('code', 'default_iso_pack')->firstOrFail();
        $draft = $overlay->draftVersion();

        $reference = IsoOverlayItem::create([
            'version_id' => $draft->id,
            'type' => 'workflow',
            'key' => 'customer_workflow_reference',
            'ref_source' => 'library',
            'ref_table' => $workflow->getTable(),
            'ref_id' => (string) $workflow->id,
            'label' => ['en' => 'Customer reference'],
            'sort_order' => 999,
        ]);

        $conflicts = $this->svc->rollbackImport($batch);

        $this->assertContains([
            'module' => 'workflows',
            'technical_key' => 'document_review',
            'reason' => 'record_referenced_by_overlay',
        ], $conflicts);
        $this->assertFalse($workflow->fresh()->trashed());
        $this->assertDatabaseHas('iso_overlay_items', ['id' => $reference->id, 'ref_id' => (string) $workflow->id]);

        $unreferencedCreatedWorkflow = IsoContentWorkflow::withTrashed()->where('technical_key', 'audit_workflow')->firstOrFail();
        $this->assertTrue($unreferencedCreatedWorkflow->trashed());
    }
}
