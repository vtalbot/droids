<?php

namespace App\Http\Controllers\Factory;

use App\Factory\Skills;
use App\Models\Activity;
use App\Models\Problem;
use App\Models\Skill;
use App\Models\ToolRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** The Tool requests list: the person grants a tool a manager asked for, or dismisses it; and removes a skill. */
class ToolRequestController extends Controller
{
    public function grant(Request $request, ToolRequest $toolRequest, Skills $skills): JsonResponse
    {
        $data = $request->validate(['grant' => ['nullable', 'string', 'max:300']]);
        $patterns = array_values(array_filter(array_map('trim', explode(',', (string) ($data['grant'] ?? '')))));
        foreach ($patterns as $pattern) {
            if (! isset(Skills::CATALOG[$pattern]) && ! Skills::validPattern($pattern)) {
                throw ValidationException::withMessages(['grant' => "\"{$pattern}\" is not an allowed-tools pattern, like WebFetch or Bash(psql:*)."]);
            }
        }
        if ($toolRequest->droid) {
            foreach ($patterns as $pattern) {
                $skills->grant($toolRequest->droid, $pattern);
            }
            Activity::create(['droid_id' => $toolRequest->droid->id, 'text' => "was given {$toolRequest->tool} by the person"]);
        }
        $toolRequest->update(['status' => 'granted', 'grant' => $patterns ? implode(',', $patterns) : null, 'decided_at' => now()]);
        if ($toolRequest->problem_id) {
            Problem::whereKey($toolRequest->problem_id)->update(['status' => 'fixed', 'fixed_at' => now()]);
        }

        return $this->state();
    }

    public function dismiss(ToolRequest $toolRequest): JsonResponse
    {
        $toolRequest->update(['status' => 'dismissed', 'decided_at' => now()]);

        return $this->state();
    }

    public function forgetSkill(Skill $skill): JsonResponse
    {
        $skill->delete();

        return $this->state();
    }
}
