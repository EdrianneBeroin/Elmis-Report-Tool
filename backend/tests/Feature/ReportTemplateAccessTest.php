<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ErpReportTemplateDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Throwable;

/**
 * Saved templates are granted per user in the ERP. These cover the two halves of that:
 * the dropdown only lists what you were granted, and the report endpoints refuse a
 * template you were not granted even if you ask for it by id.
 */
class ReportTemplateAccessTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_ID = 2;

    private const ORG_ID = 3;

    private const USER_WITH_TEMPLATES = 2584249536305;

    private const USER_WITHOUT_TEMPLATES = 2334344656996;

    protected function setUp(): void
    {
        parent::setUp();

        try {
            DB::connection('sqlsrv_metadata')->select('SELECT TOP 1 1 FROM metadata.ReportTemplate');
        } catch (Throwable $e) {
            $this->markTestSkipped('METADATAWEB is not reachable from this machine.');
        }
    }

    private function userWith(int $erpUserId): User
    {
        return User::factory()->create([
            'tenant_id' => self::TENANT_ID,
            'org_id' => self::ORG_ID,
            'erp_user_id' => $erpUserId,
        ]);
    }

    public function test_dropdown_lists_only_templates_granted_to_the_signed_in_user(): void
    {
        $granted = ErpReportTemplateDirectory::forUser(
            self::TENANT_ID,
            ErpReportTemplateDirectory::formIdFor('a10-monthly-inventory'),
            self::USER_WITH_TEMPLATES,
            self::ORG_ID,
        );

        $response = $this->actingAs($this->userWith(self::USER_WITH_TEMPLATES))
            ->getJson('/api/reports/a10-monthly-inventory/templates')
            ->assertOk();

        $templates = $response->json('templates');

        $this->assertSame('--None--', $templates[0]['name']);
        $this->assertCount(count($granted) + 1, $templates);
    }

    public function test_a_user_granted_nothing_sees_only_none(): void
    {
        $user = $this->userWith(self::USER_WITHOUT_TEMPLATES);

        foreach (['a10-monthly-inventory', 'current-stock-status', 'near-expiry'] as $reportKey) {
            $templates = $this->actingAs($user)
                ->getJson("/api/reports/{$reportKey}/templates")
                ->assertOk()
                ->json('templates');

            $this->assertCount(1, $templates, "{$reportKey} should offer only --None--");
            $this->assertSame('--None--', $templates[0]['name']);
        }
    }

    public function test_a10_runs_without_a_date_range(): void
    {
        $granted = ErpReportTemplateDirectory::forUser(
            self::TENANT_ID,
            ErpReportTemplateDirectory::formIdFor('a10-monthly-inventory'),
            self::USER_WITH_TEMPLATES,
            self::ORG_ID,
        );

        if ($granted === []) {
            $this->markTestSkipped('The fixture user has no A10 templates.');
        }

        // The range only labels the header, so omitting it must not block the run.
        $response = $this->actingAs($this->userWith(self::USER_WITH_TEMPLATES))
            ->getJson('/api/reports/a10-monthly-inventory/data?template_id='.$granted[0]['id'])
            ->assertOk();

        $this->assertNotNull($response->json('period.from_date'));
        $this->assertNotNull($response->json('period.to_date'));
    }

    public function test_running_a_template_granted_to_someone_else_is_refused(): void
    {
        $granted = ErpReportTemplateDirectory::forUser(
            self::TENANT_ID,
            ErpReportTemplateDirectory::formIdFor('near-expiry'),
            self::USER_WITH_TEMPLATES,
            self::ORG_ID,
        );

        if ($granted === []) {
            $this->markTestSkipped('The fixture user has no Near Expiry templates to borrow.');
        }

        // The guard runs before any report query, so this must not touch the ERP report DB.
        $this->actingAs($this->userWith(self::USER_WITHOUT_TEMPLATES))
            ->getJson('/api/reports/near-expiry/data?template_id='.$granted[0]['id'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('template_id');
    }
}
