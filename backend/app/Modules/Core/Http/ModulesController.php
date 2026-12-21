<?php

namespace App\Modules\Core\Http;

use App\Modules\Core\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// modules / module_plans / agency_modules. Everyone signed in reads the catalog, staff read their own agency's
// modules, and only platform admins write (the admin panel).
class ModulesController
{
    public function catalog()
    {
        return ['modules' => DB::table('modules')->orderBy('sort')->get(), 'plans' => DB::table('module_plans')->get()];
    }

    public function forAgency(Request $request, string $agency)
    {
        Access::agency($agency);
        Access::staff($request->user(), $agency);

        return DB::table('agency_modules')->where('agency_id', $agency)->get();
    }

    public function agencies(Request $request)
    {
        Access::platformAdmin($request->user());

        return DB::table('agencies')->orderBy('created_at')->get();
    }

    public function saveModule(Request $request, string $id)
    {
        Access::platformAdmin($request->user());
        $d = $request->validate(['name' => 'required|string|max:100', 'description' => 'nullable|string', 'sort' => 'integer', 'active' => 'boolean']);
        DB::table('modules')->updateOrInsert(['id' => $id], $d);

        return DB::table('modules')->find($id);
    }

    public function deleteModule(Request $request, string $id)
    {
        Access::platformAdmin($request->user());
        DB::table('modules')->where('id', $id)->delete();

        return response()->noContent();
    }

    public function savePlan(Request $request, string $id)
    {
        Access::platformAdmin($request->user());
        $d = $request->validate(['module_id' => 'required|exists:modules,id', 'name' => 'required|string|max:100', 'price_usd' => 'numeric|min:0', 'active' => 'boolean']);
        DB::table('module_plans')->updateOrInsert(['id' => $id], $d);

        return DB::table('module_plans')->find($id);
    }

    public function deletePlan(Request $request, string $id)
    {
        Access::platformAdmin($request->user());
        DB::table('module_plans')->where('id', $id)->delete();

        return response()->noContent();
    }

    public function saveAgencyModule(Request $request, string $agency, string $module)
    {
        Access::platformAdmin($request->user());
        Access::agency($agency);
        $d = $request->validate(['status' => 'required|in:active,trial,off', 'plan_id' => 'nullable|exists:module_plans,id']);
        abort_unless(DB::table('modules')->where('id', $module)->exists(), 404);
        DB::table('agency_modules')->updateOrInsert(['agency_id' => $agency, 'module_id' => $module], $d + ['updated_at' => now()]);

        return DB::table('agency_modules')->where(['agency_id' => $agency, 'module_id' => $module])->first();
    }
}
