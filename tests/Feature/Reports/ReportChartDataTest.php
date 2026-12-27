<?php

namespace Tests\Feature\Reports;

use App\Enums\Role;
use App\Models\Block;
use App\Models\Floor;
use App\Models\Hostel;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Report charts get their labels from a JSON literal inside an inline
 * <script>. Hostel names are typed in by staff, so a name containing
 * "</script>" must not be able to end that script block early.
 */
class ReportChartDataTest extends TestCase
{
    use RefreshDatabase;

    private const PAYLOAD = '</script><script>window.__xss=1</script>';

    public function test_hostel_names_in_chart_data_cannot_close_the_script_tag(): void
    {
        $admin = User::factory()->create(['role' => Role::Admin]);
        $hostel = Hostel::factory()->create(['name' => self::PAYLOAD]);
        $block = Block::factory()->create(['hostel_id' => $hostel->id]);
        Room::factory()->create(['floor_id' => Floor::factory()->create(['block_id' => $block->id])->id]);

        foreach (['hostels', 'occupancy'] as $type) {
            $response = $this->actingAs($admin)->get("/reports/{$type}");
            $response->assertOk();
            $html = $response->getContent();

            $this->assertStringNotContainsString('<script>window.__xss=1', $html, "{$type} report");
            // The name still reaches the chart, as escaped JSON.
            $this->assertStringContainsString('\u003C\/script\u003E\u003Cscript\u003Ewindow.__xss=1', $html, "{$type} report");
        }
    }
}
