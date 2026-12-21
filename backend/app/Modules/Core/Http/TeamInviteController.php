<?php

namespace App\Modules\Core\Http;

use App\Models\AgencyMember;
use App\Modules\Core\Access;
use App\Modules\Core\Invites;
use App\Modules\Core\TeamAccess;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Edge function team-invite. Body: {action: create|revoke|update, ...}. Owners only; the agency always comes
// from the invite/member row, never from the caller's say-so.
class TeamInviteController
{
    public function __invoke(Request $request)
    {
        $body = $request->json()->all();
        $action = $body['action'] ?? null;
        $invite = $member = null;
        if ($action === 'create') {
            $agencyId = is_string($body['agencyId'] ?? null) ? $body['agencyId'] : null;
        } elseif ($action === 'revoke') {
            $invite = $this->find('team_invites', $body['inviteId'] ?? null);
            $agencyId = $invite?->agency_id;
        } elseif ($action === 'update') {
            $member = Str::isUuid($body['memberId'] ?? '') ? AgencyMember::find($body['memberId']) : null;
            $agencyId = $member?->agency_id;
        } else {
            return response()->json(['error' => 'Unknown action'], 400);
        }
        if (! $agencyId) {
            return response()->json(['error' => 'Not found'], 404);
        }

        $user = $request->user();
        Access::agencyPermission($user, $agencyId);
        // Managing the team is for owners only; it is not a delegable permission.
        Access::owner($user, $agencyId, 'Only the agency owner can manage the team');

        if ($action === 'revoke') {
            if ($invite->accepted_at) {
                return response()->json(['error' => 'This invite was already accepted'], 409);
            }
            DB::table('team_invites')->where('id', $invite->id)->delete();
            Invites::dropUnusedLogin(strtolower($invite->email));

            return response()->json(['success' => true]);
        }

        if ($action === 'update') {
            ['role' => $role, 'permissions' => $permissions] = TeamAccess::parse($body);
            if (in_array($member->role, ['owner', 'client'], true)) {
                return response()->json(['error' => "This member's role can't be changed here"], 409);
            }
            if ($member->user_id === $user->id) {
                return response()->json(['error' => "You can't change your own role"], 409);
            }
            $member->update(['role' => $role, 'permissions' => $role === 'admin' ? $permissions : []]);

            return response()->json(['success' => true]);
        }

        $email = TeamAccess::email($body['email'] ?? null);
        ['role' => $role, 'permissions' => $permissions] = TeamAccess::parse($body);
        if (Invites::emailTaken($email)) {
            return response()->json(['error' => 'That email already has a WOB account. Ask them to use a different email.'], 409);
        }
        try {
            return DB::transaction(function () use ($agencyId, $email, $role, $permissions, $user, $request) {
                $id = (string) Str::uuid();
                DB::table('team_invites')->insert([
                    'id' => $id, 'agency_id' => $agencyId, 'email' => $email, 'role' => $role,
                    'permissions' => json_encode($permissions), 'created_by' => $user->id, 'created_at' => now(),
                ]);

                return response()->json(['success' => true, 'inviteId' => $id, 'link' => Invites::createLogin($email, $request)]);
            });
        } catch (QueryException) {
            return response()->json(['error' => 'An invite for that email is already pending'], 409);
        }
    }

    private function find(string $table, mixed $id): ?object
    {
        return Str::isUuid($id ?? '') ? DB::table($table)->where('id', $id)->first() : null;
    }
}
