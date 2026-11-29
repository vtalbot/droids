<?php

namespace Tests\Feature;

use App\Factory\Hierarchy;
use App\Models\Droid;
use App\Models\MemoryEntry;
use App\Models\Project;
use App\Models\User;
use App\Runs\Memory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HierarchyTest extends TestCase
{
    use RefreshDatabase;

    private Project $shop;

    private Project $blog;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Project::create(['slug' => 'shop', 'name' => 'Shop', 'repo' => 'vtalbot/shop', 'board' => 'Roadmap', 'color' => 'red']);
        $this->blog = Project::create(['slug' => 'blog', 'name' => 'Blog', 'repo' => 'vtalbot/blog', 'board' => 'Roadmap', 'color' => 'blue']);
    }

    private function droid(string $role, ?Project $project = null, array $extra = []): Droid
    {
        $this->n++;

        return Droid::create([
            'slug' => "d{$this->n}", 'unit' => sprintf('CL-%02d', $this->n), 'name' => "Droid{$this->n}",
            'provider' => 'claude', 'model' => 'Sonnet 5.5', 'role' => $role, 'project_id' => $project?->id, ...$extra,
        ]);
    }

    public function test_droids_take_their_roles_seat(): void
    {
        $builder = $this->droid('Builder', $this->shop);
        $this->assertSame(Hierarchy::EXECUTOR, $builder->level);
        $this->assertSame('engineering', $builder->department);

        $builder->update(['role' => 'Tech Lead']);
        $this->assertSame(Hierarchy::LEAD, $builder->fresh()->level);

        $this->assertNull($this->droid('Mechanic', $this->shop)->level);
        $director = $this->droid('Director', $this->shop, ['department' => 'design']);
        $this->assertSame('design', $director->department);
        $this->assertNull($director->project_id, 'Directors serve every project');
    }

    public function test_the_manager_is_the_nearest_filled_seat_above(): void
    {
        $builder = $this->droid('Builder', $this->shop);
        $planner = $this->droid('Planner', $this->shop);
        $ceo = $this->droid('CEO');
        $hierarchy = app(Hierarchy::class);

        // No Tech Lead: the Product Owner.
        $this->assertTrue($hierarchy->manager($builder)->is($planner));

        $lead = $this->droid('Tech Lead', $this->shop);
        $this->assertTrue($hierarchy->manager($builder)->is($lead));
        // A Lead on another project, or in another department, is not this builder's manager.
        $this->droid('Tech Lead', $this->blog);
        $this->droid('QA Lead', $this->shop);
        $this->assertTrue($hierarchy->manager($builder)->is($lead));

        $orchestrator = $this->droid('Orchestrator', $this->shop);
        $director = $this->droid('Director');
        $this->assertSame(
            [$lead->id, $planner->id, $orchestrator->id, $director->id, $ceo->id],
            array_map(fn (Droid $d) => $d->id, $hierarchy->chain($builder)),
        );
        $this->assertNull($hierarchy->manager($ceo));
    }

    public function test_staff_answer_to_the_producer(): void
    {
        $mechanic = $this->droid('Mechanic', $this->shop);
        $orchestrator = $this->droid('Orchestrator', $this->shop);

        $this->assertTrue(app(Hierarchy::class)->manager($mechanic)->is($orchestrator));
    }

    public function test_project_memory_stays_on_its_project(): void
    {
        $shopBuilder = $this->droid('Builder', $this->shop);
        $blogBuilder = $this->droid('Builder', $this->blog);
        $memory = app(Memory::class);

        $this->assertNotNull($memory->write($shopBuilder, 'project', 'Checkout uses the test keys in staging.', $this->shop));
        $this->assertNull($memory->write($blogBuilder, 'project', 'Not my project.', $this->shop), 'only droids on the project write there');

        $this->assertCount(1, $memory->visible($shopBuilder, $this->shop));
        $this->assertCount(0, $memory->visible($blogBuilder, $this->blog));
        $this->assertCount(0, $memory->visible($blogBuilder, $this->shop), 'a droid off the project does not read it');
    }

    public function test_droids_read_their_level_and_below_and_write_no_higher(): void
    {
        $builder = $this->droid('Builder', $this->shop);
        $lead = $this->droid('Tech Lead', $this->shop);
        $memory = app(Memory::class);

        $this->assertNotNull($memory->write($lead, 'department', 'Split cards over 400 changed lines.'));
        $this->assertNotNull($memory->write($lead, 'department', 'Always add a Pest test with a migration.', level: 0));
        $this->assertNull($memory->write($builder, 'level', 'Leads only.', level: 1), 'no writing above its own level');

        $this->assertSame(['Always add a Pest test with a migration.'], $memory->visible($builder, $this->shop)->pluck('text')->all());
        $this->assertCount(2, $memory->visible($lead, $this->shop));
        $this->assertCount(0, $memory->visible($this->droid('Designer', $this->shop), $this->shop), 'another department');
    }

    public function test_lessons_for_every_project_may_not_name_one(): void
    {
        $director = $this->droid('Director');
        $memory = app(Memory::class);

        $this->assertNull($memory->write($director, 'department', 'The Shop checkout needs retries.'));
        $this->assertNull($memory->write($director, 'level', 'Watch vtalbot/blog deploys.'));
        $this->assertNotNull($memory->write($director, 'department', 'Payment calls need retries with backoff.'));
        $this->assertNull($memory->write($director, 'department', 'Payment calls need retries with backoff.'), 'no duplicates');
    }

    public function test_prompts_carry_the_seat_and_the_scoped_memory(): void
    {
        $builder = $this->droid('Builder', $this->shop);
        $lead = $this->droid('Tech Lead', $this->shop);
        app(Memory::class)->write($lead, 'project', 'Run composer test before pushing.', $this->shop, 0);

        $this->assertStringContainsString("You report to {$lead->unit} {$lead->name}, the Lead.", app(Hierarchy::class)->seatLine($builder, $this->shop));
        $lines = implode("\n", app(Memory::class)->promptLines($this->shop, true, $builder));
        $this->assertStringContainsString('- Run composer test before pushing. (for this project)', $lines);
    }

    public function test_the_store_shows_seats_and_lessons_and_the_person_can_forget_one(): void
    {
        $builder = $this->droid('Builder', $this->shop);
        $lead = $this->droid('Tech Lead', $this->shop);
        $entry = app(Memory::class)->write($lead, 'project', 'Seed data lives in data/demo.json.', $this->shop, 0);

        $this->actingAs(User::factory()->create());
        $store = $this->getJson('/factory/state')->assertOk()->json('store');
        $row = collect($store['droids'])->firstWhere('id', $builder->slug);
        $this->assertSame(0, $row['level']);
        $this->assertSame($lead->slug, $row['manager']);
        $this->assertSame('Seed data lives in data/demo.json.', $store['lessons'][0]['text']);

        $this->deleteJson("/factory/memories/{$entry->id}")->assertOk();
        $this->assertSame(0, MemoryEntry::count());
    }

    public function test_a_global_seat_cannot_be_put_on_a_project(): void
    {
        $ceo = $this->droid('CEO');
        $this->actingAs(User::factory()->create())
            ->patchJson("/factory/droids/{$ceo->slug}", ['project' => 'shop'])
            ->assertUnprocessable();
    }
}
