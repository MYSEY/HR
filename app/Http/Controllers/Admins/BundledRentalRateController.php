<?php

namespace App\Http\Controllers\Admins;

use App\Http\Controllers\Controller;
use App\Models\BundledRentalRate;
use App\Models\permissions;
use App\Models\Position;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;   // ← Laravel (ដក Nette\Schema\ValidationException ចេញ)

class BundledRentalRateController extends Controller
{
    /**
     * type => របៀបបញ្ចូលទិន្នន័យ (ត្រូវនឹង SECTION ក្នុង JS)
     * បន្ថែម type ថ្មីត្រង់នេះ នៅពេល UI គាំទ្រ
     */
    private const MODE = [
        'motorcycle'     => 'rates',      // ច្រើនជួរ: from, to, currency, amount, positions
        'tablet'         => 'amount',     // currency + amount
        'leave'          => 'leave',      // leave_day
        'staff_transfer' => 'transfer',   // transfer_day
    ];

    public function index()
    {
        $permission = permissions::where('role_id', Auth::user()->role_id)->where("url", "bundled-rental-rate")->first();
        if (!$permission || $permission->is_view != "1") {
            return view('upgrade.access_page');
        }

        $positionNames = Position::pluck('name_english', 'id');   // [id => name]

        $rows = BundledRentalRate::orderByDesc('group_id')->orderBy('from')->orderBy('to')->get();

        $groups = $rows->groupBy('group_id')->map(function ($g) use ($positionNames) {
            $first = $g->first();

            $rates = $g->groupBy(fn ($i) => ($i->from ?? 'N') . '_' . ($i->to ?? 'N') . '_' . ($i->currency ?? 'USD') . '_' . (float) $i->amount)
                ->map(function ($x) use ($positionNames) {
                    $f = $x->first();

                    return [
                        'from'      => $f->from,
                        'to'        => $f->to,
                        'currency'  => $f->currency ?? 'USD',
                        'amount'    => (float) $f->amount,
                        'positions' => $x->pluck('position_id')->filter()
                            ->map(fn ($id) => $positionNames[$id] ?? $id)->values()->all(),
                    ];
                })
                ->sortBy('from')->values();

            return [
                'id'             => $first->group_id,
                'name'           => $first->name,
                'type'           => $first->type ?: 'motorcycle',
                'company_policy' => (bool) $first->company_policy,
                'rates'          => $rates,
                'leave_day'      => $first->leave_day,
                'transfer_day'   => $first->transfer_day,
                'created_at'     => $first->created_at,
            ];
        })->values();

        return view('bundled_rental_rates.index', compact('groups', 'permission'));
    }

    public function formCreate()
    {
        $positions = Position::get();

        return view('bundled_rental_rates.form_setup', compact('positions'));
    }

    public function formEdit($id)
    {
        $rates = BundledRentalRate::where('group_id', $id)
            ->orderBy('from', 'asc')
            ->orderBy('to', 'asc')
            ->get();

        if ($rates->isEmpty()) {
            return redirect()->back()->with('error', 'Data not found');
        }

        $groupedRates = $rates->groupBy(function ($item) {
            return ($item->from ?? 'NULL') . '_' . ($item->to ?? 'NULL') . '_' . ($item->currency ?? 'USD') . '_' . (float) $item->amount;
        })->map(function ($group) {
            $first = $group->first();

            return [
                'from'              => $first->from,
                'to'                => $first->to,
                'company_policy'    => $first->company_policy,
                'currency'          => $first->currency,
                'amount'            => $first->amount,
                'position_ids'      => $group->pluck('position_id')->filter()->values()->toArray(),
                'type'              => $first->type,
                'transfer_day'      => $first->transfer_day,
                'leave_day'         => $first->leave_day,
            ];
        })->sortBy('from')->values();

        $groupName     = $rates->first()->name ?? '';
        $companyPolicy = (bool) ($rates->first()->company_policy ?? false);     // ← ថ្មី: ផ្ញើទៅ Blade
        $positions     = Position::all();

        return view('bundled_rental_rates.form_setup', compact('id', 'groupName', 'companyPolicy', 'groupedRates', 'positions'));
    }

    public function create() {}
    public function show($id) {}
    public function edit($id) {}

    /**
     * Create payload:
     * { type, company_policy (true/false), datas: [{ name, type, from, to, currency, amount, id_positions, leave_day, transfer_day }] }
     */
    public function store(Request $request)
    {
        $type = $request->input('type');

        $request->validate(array_merge([
            'type'           => ['required', Rule::in(array_keys(self::MODE))],
            'datas'          => ['required', 'array', 'min:1'],
            'datas.*.name'   => ['required', 'string', 'max:255'],
        ], $this->typeRules($type, 'datas', 'id_positions')));

        $items  = $request->input('datas', []);
        $policy = $request->boolean('company_policy');

        $this->assertYearRange($items, 'datas');

        // ឆែក Position ស្ទួនក្នុងចន្លោះឆ្នាំ (ទាំងក្នុង request និងក្នុង DB ដែល company_policy ដូចគ្នា)
        $errors = $this->duplicateErrors($type, $items, 'id_positions', $policy); 
        if ($errors) {
            return response()->json([
                'status'  => 422,
                'message' => 'មិនអាចរក្សាទុកបានទេ ដោយសារទិន្នន័យមានរួចហើយ!',
                'errors'  => $errors,
            ], 422);
        } 

        try {
            DB::transaction(function () use ($items, $type, $policy) {
                // group_id ថ្មី (នៅក្នុង transaction + lock ដើម្បីកុំឱ្យស្ទួនពេលមានអ្នកប្រើពីរនាក់ក្នុងពេលតែមួយ)
                // DB::table រាប់ទាំង row ដែលបាន soft delete ដើម្បីកុំឱ្យប្រើ group_id ឡើងវិញ
                $groupId = (int) DB::table('bundled_rental_rates')->lockForUpdate()->max('group_id') + 1;

                $rows = $this->buildRows($groupId, $type, $items[0]['name'], $policy, $items, 'id_positions', [
                    'created_by' => Auth::id(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                BundledRentalRate::insert($rows);
            });

            return response()->json(['status' => 200, 'message' => __('lang.created_successfully')], 200);

        } catch (\Throwable $e) {
            report($e);

            return response()->json(['status' => 500, 'message' => 'មានបញ្ហាក្នុងការរក្សាទុក!'], 500);   // មិនបង្ហាញសារ SQL ដល់អ្នកប្រើ
        }
    }

    /**
     * Edit payload:
     * { group_id, name, type, company_policy (true/false), rates: [{ from, to, currency, amount, position_ids, leave_day, transfer_day }] }
     */
    public function update(Request $request)
    {
        $type = $request->input('type');

        $request->validate(array_merge([
            'group_id'       => ['required', 'exists:bundled_rental_rates,group_id'],
            'name'           => ['required', 'string', 'max:255'],
            'type'           => ['required', Rule::in(array_keys(self::MODE))],
            'company_policy' => ['required', 'boolean'],
            'rates'          => ['required', 'array', 'min:1'],
        ], $this->typeRules($type, 'rates', 'position_ids')));

        $items   = $request->input('rates', []);
        $policy  = $request->boolean('company_policy');
        $groupId = (int) $request->input('group_id');

        $this->assertYearRange($items, 'rates');

        $errors = $this->duplicateErrors($type, $items, 'position_ids', $policy, $groupId);
        if ($errors) {
            return response()->json([
                'status'  => 422,
                'message' => 'មិនអាចរក្សាទុកបានទេ ដោយសារទិន្នន័យមានរួចហើយ!',
                'errors'  => $errors,
            ], 422);
        }

        try {
            DB::transaction(function () use ($request, $items, $type, $policy, $groupId) {
                $old = BundledRentalRate::where('group_id', $groupId)->orderBy('id')->first();   // រក្សា created_by/created_at ដើម

                BundledRentalRate::where('group_id', $groupId)->delete();

                $rows = $this->buildRows($groupId, $type, $request->input('name'), $policy, $items, 'position_ids', [
                    'created_by' => $old->created_by ?? Auth::id(),
                    'created_at' => $old->created_at ?? now(),
                    'updated_at' => now(),
                ]);

                BundledRentalRate::insert($rows);
            });

            return response()->json(['status' => 200, 'message' => __('lang.the_process_has_been_successfully')]);

        } catch (\Throwable $e) {
            report($e);

            return response()->json(['status' => 500, 'message' => 'មានបញ្ហាក្នុងការរក្សាទុក!'], 500);
        }
    }

    public function destroy(Request $request)
    {
        $request->validate(['id' => 'required']);      // id = group_id

        try {
            $deleted = DB::transaction(function () use ($request) {
                // បើ model ប្រើ SoftDeletes ហើយចង់លុបពិត: ->forceDelete()
                return BundledRentalRate::where('group_id', $request->id)->delete();
            });

            if ($deleted === 0) {
                return $this->destroyResponse($request, 404, 'Data not found.');
            }

            return $this->destroyResponse($request, 200, 'Deleted successfully.');

        } catch (QueryException $e) {
            $msg = $e->getCode() === '23000' ? 'Cannot delete: this data is being used.' : 'Delete fail.';

            return $this->destroyResponse($request, 409, $msg);

        } catch (\Throwable $e) {
            report($e);

            return $this->destroyResponse($request, 500, 'Delete fail.');
        }
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Row ដែលមាន key ដូចគ្នាគ្រប់ type (BundledRentalRate::insert() ត្រូវការ key ដូចគ្នាគ្រប់ row)
     * type ដែលគ្មាន Position (tablet/leave/staff_transfer) = ១ row ដែល position_id = null
     */
    private function buildRows(int $groupId, string $type, ?string $name, bool $policy, array $items, string $posKey, array $audit): array
    {
        $rows = [];

        foreach ($items as $item) {
            $positionIds = array_values(array_filter((array) ($item[$posKey] ?? []), fn ($v) => $v !== null && $v !== ''));
            if (empty($positionIds)) {
                $positionIds = [null];
            }

            foreach ($positionIds as $positionId) {
                $rows[] = [
                    'group_id'       => $groupId,
                    'name'           => $name,
                    'type'           => $type,
                    'company_policy' => $policy,
                    'from'           => $item['from'] ?? null,
                    'to'             => $item['to'] ?? null,
                    'currency'       => $item['currency'] ?? null,
                    'amount'         => $item['amount'] ?? null,
                    'position_id'    => $positionId,
                    'leave_day'      => $item['leave_day'] ?? null,
                    'transfer_day'   => $item['transfer_day'] ?? null,
                ] + $audit;
            }
        }

        return $rows;
    }

    /** Validation តាម type ($p = 'datas' ឬ 'rates', $pos = id_positions / position_ids) */
    private function typeRules(?string $type, string $p, string $pos): array
    {
        $mode = is_string($type) ? (self::MODE[$type] ?? null) : null;

        return match ($mode) {
            'rates' => [
                "$p.*.from"     => ['required', 'integer', 'min:0'],
                "$p.*.to"       => ['required', 'integer', 'min:0'],
                "$p.*.currency" => ['required', Rule::in(['USD', 'KHR'])],
                "$p.*.amount"   => ['required', 'numeric', 'min:0'],
                "$p.*.$pos"     => ['required', 'array', 'min:1'],
            ],
            'amount' => [
                "$p.*.currency" => ['required', Rule::in(['USD', 'KHR'])],
                "$p.*.amount"   => ['required', 'numeric', 'min:0'],
            ],
            'leave' => [
                "$p.*.leave_day" => ['required', 'numeric', 'gt:0'],               // អនុញ្ញាត 1.5
            ],
            'transfer' => [
                "$p.*.transfer_day" => ['required', 'integer', 'between:1,31'],
            ],
            default => [],
        };
    }

    // From Year ត្រូវតូចជាង ឬស្មើ To Year
    private function assertYearRange(array $items, string $key): void
    {
        foreach ($items as $i => $item) {
            $from = $item['from'] ?? null;
            $to   = $item['to'] ?? null;

            if ($from !== null && $to !== null && (int) $from > (int) $to) {
                throw ValidationException::withMessages([
                    "$key.$i.to" => 'To Year must be greater than or equal to From Year.',
                ]);
            }
        }
    }

    /**
     * ឆែកស្ទួនគ្រប់ group (មិនកំណត់ក្នុង group_id តែមួយ)
     *   - motorcycle        : company_policy + position_id + from/to ជាន់គ្នា → មិនឱ្យ create/update
     *   - type ផ្សេង        : មាន type នោះក្នុង table ហើយ → មិនឱ្យ save ទៀត
     * $ignoreGroupId = group ដែលកំពុងកែ (Update ប៉ុណ្ណោះ) ដើម្បីកុំឱ្យប៉ះទង្គិចនឹង row របស់ខ្លួនឯង
     */
    private function duplicateErrors(string $type, array $items, string $posKey, bool $policy, ?int $ignoreGroupId = null): array
    {
        return $type === 'motorcycle'
            ? $this->overlapErrors($items, $posKey, $policy, $ignoreGroupId)
            : $this->typeExistsErrors($type, $ignoreGroupId);
    }

    // ---------- motorcycle ----------
    private function overlapErrors(array $items, string $posKey, bool $policy, ?int $ignoreGroupId = null): array
    {
        $positionIds = collect($items)->pluck($posKey)->flatten()->filter()->unique()->values();
        if ($positionIds->isEmpty()) {
            return [];
        }

        $existing = BundledRentalRate::where(fn ($q) => $q->where('type', 'motorcycle')->orWhereNull('type'))   // type NULL = ទិន្នន័យចាស់ (ពេលមុន store() មិនរក្សា type)
            ->whereRaw('COALESCE(company_policy, 0) = ?', [(int) $policy])
            ->whereIn('position_id', $positionIds)
            ->when($ignoreGroupId, fn ($q) => $q->where('group_id', '!=', $ignoreGroupId))
            ->get(['group_id', 'name', 'position_id', 'from', 'to']);

        $names  = Position::whereIn('id', $positionIds)->pluck('name_english', 'id');
        $errors = [];
        $seen   = [];     // [position_id => [[from, to], ...]] ក្នុង request

        foreach ($items as $item) {
            $from = (int) ($item['from'] ?? 0);
            $to   = (int) ($item['to'] ?? 0);

            foreach ((array) ($item[$posKey] ?? []) as $pid) {
                if ($pid === null || $pid === '') continue;

                $label = $names[$pid] ?? $pid;

                // ជាន់គ្នា (រួមទាំងស្មើគ្នាទាំងស្រុង) ជាមួយ group ផ្សេងក្នុង DB
                $hit = $existing->where('position_id', $pid)
                    ->first(fn ($r) => (int) $r->from <= $to && (int) $r->to >= $from);

                if ($hit) {
                    $errors[] = "Position: [{$label}] ឆ្នាំ {$from}–{$to} ជាន់នឹង «{$hit->name}» (ឆ្នាំ {$hit->from}–{$hit->to}) ដែលមានរួចហើយ!";
                } elseif (collect($seen[$pid] ?? [])->contains(fn ($r) => $r[0] <= $to && $r[1] >= $from)) {
                    $errors[] = "Position: [{$label}] មានជួរជាន់គ្នាក្នុងទម្រង់ដែលអ្នកកំពុងបំពេញ (ឆ្នាំ {$from}–{$to})!";
                }

                $seen[$pid][] = [$from, $to];
            }
        }

        return array_values(array_unique($errors));
    }

    // ---------- type ផ្សេង (tablet, leave, staff_transfer, ...) ----------
    private function typeExistsErrors(string $type, ?int $ignoreGroupId = null): array
    {
        $hit = BundledRentalRate::where('type', $type)
            // ->whereRaw('COALESCE(company_policy, 0) = ?', [(int) $policy])   // ← បើចង់ឱ្យ ១ ក្នុងមួយ company_policy: បើកបន្ទាត់នេះ ហើយបន្ថែម $policy ក្នុង parameter
            ->when($ignoreGroupId, fn ($q) => $q->where('group_id', '!=', $ignoreGroupId))
            ->orderBy('group_id')
            ->first(['group_id', 'name']);

        return $hit
            ? ["Type [{$type}] មានទិន្នន័យរួចហើយ («{$hit->name}») មិនអាចបន្ថែមបានទៀតទេ!"]
            : [];
    }

    // AJAX (Swal ក្នុងទំព័របញ្ជី) → JSON ; form ធម្មតា → redirect + Toastr
    private function destroyResponse(Request $request, int $code, string $message)
    {
        if ($request->expectsJson()) {
            return response()->json(['status' => $code, 'message' => $message], $code);
        }

        $code === 200 ? Toastr::success($message, 'Success') : Toastr::error($message, 'Error');

        return redirect()->back();
    }
}