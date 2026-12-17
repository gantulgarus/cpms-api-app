<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contractor;
use App\Models\ContractorAttendance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ContractorAttendanceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $ownContractorId = $user->role === 'contractor' ? $user->contractor_id : null;
        abort_unless($ownContractorId || $user->canManageContractors() || in_array($user->role, ['director', 'general_engineer'], true), 403, 'Танд ирц харах эрх байхгүй.');

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'contractorId' => ['nullable', 'uuid', 'exists:contractors,id'],
        ]);

        $rows = ContractorAttendance::query()
            ->with('contractor:id,name')
            ->when($validated['date'] ?? null, fn ($query, $date) => $query->whereDate('date', $date))
            ->when($ownContractorId, fn ($query) => $query->where('contractor_id', $ownContractorId))
            ->when(! $ownContractorId && ($validated['contractorId'] ?? null), fn ($query) => $query->where('contractor_id', $validated['contractorId']))
            ->orderBy('date')->orderBy('contractor_id')->get()
            ->map(fn (ContractorAttendance $row) => [
                'id' => $row->id,
                'contractorId' => $row->contractor_id,
                'contractorName' => $row->contractor->name,
                'date' => $row->date->format('Y-m-d'),
                'checkInAt' => $row->check_in_at?->toISOString(),
                'checkOutAt' => $row->check_out_at?->toISOString(),
            ]);

        return response()->json(['data' => $rows, 'meta' => ['total' => $rows->count(), 'page' => 1, 'pageSize' => max($rows->count(), 1)]]);
    }

    public function record(Request $request, string $action): JsonResponse
    {
        abort_unless(in_array($action, ['check-in', 'check-out'], true), 404);
        $user = $request->user();
        $ownContractorId = $user->role === 'contractor' ? $user->contractor_id : null;
        abort_unless($ownContractorId || $user->canManageContractors(), 403, 'Танд ирц бүртгэх эрх байхгүй.');

        $validated = $request->validate([
            'contractorId' => ['nullable', 'uuid', 'exists:contractors,id'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);
        $contractorId = $ownContractorId ?? ($validated['contractorId'] ?? null);
        if (! $contractorId || ($ownContractorId && isset($validated['contractorId']) && $ownContractorId !== $validated['contractorId'])) {
            throw ValidationException::withMessages(['contractorId' => 'Гүйцэтгэгч сонгоно уу.']);
        }
        $contractor = Contractor::findOrFail($contractorId);

        $record = DB::transaction(function () use ($contractor, $validated, $action) {
            $row = ContractorAttendance::query()->where('contractor_id', $contractor->id)->whereDate('date', $validated['date'])->lockForUpdate()->first();
            if (! $row) {
                $row = ContractorAttendance::create(['contractor_id' => $contractor->id, 'date' => $validated['date']]);
            }
            if ($action === 'check-in') {
                if ($row->check_in_at) throw ValidationException::withMessages(['attendance' => 'Өнөөдрийн ирсэн цаг аль хэдийн бүртгэгдсэн байна.']);
                $row->check_in_at = now();
            } else {
                if (! $row->check_in_at) throw ValidationException::withMessages(['attendance' => 'Эхлээд ирсэн цагаа бүртгэнэ үү.']);
                if ($row->check_out_at) throw ValidationException::withMessages(['attendance' => 'Өнөөдрийн тарсан цаг аль хэдийн бүртгэгдсэн байна.']);
                $row->check_out_at = now();
            }
            $row->save();
            return $row->load('contractor:id,name');
        });

        return response()->json(['data' => [
            'id' => $record->id,
            'contractorId' => $record->contractor_id,
            'contractorName' => $record->contractor->name,
            'date' => $record->date->format('Y-m-d'),
            'checkInAt' => $record->check_in_at?->toISOString(),
            'checkOutAt' => $record->check_out_at?->toISOString(),
        ]]);
    }
}
