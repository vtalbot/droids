<?php

namespace App\Http\Controllers\Factory;

use App\Factory\Escalations;
use App\Models\Escalation;
use App\Models\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** The Company page: the person answers what only it decides, reverses a decision, or hands work back to the droids. */
class CompanyController extends Controller
{
    /** Answer a reserved or parked escalation, or reverse a decision with the person's own. */
    public function answer(Request $request, Escalation $escalation, Escalations $escalations): JsonResponse
    {
        $data = $request->validate(['answer' => ['required', 'string', 'max:3000']]);
        if (! $escalations->personDecides($escalation, $data['answer'])) {
            throw ValidationException::withMessages(['answer' => 'This one is still being decided by the droids.']);
        }

        return $this->state();
    }

    /** Hand a reserved or parked escalation back to the hierarchy. */
    public function handBack(Request $request, Escalation $escalation, Escalations $escalations): JsonResponse
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $escalations->handBack($escalation, $data['note'] ?? null);

        return $this->state();
    }

    /** Close a problem no meeting could fix. */
    public function dismissProblem(Problem $problem): JsonResponse
    {
        $problem->update(['status' => 'dismissed']);

        return $this->state();
    }
}
