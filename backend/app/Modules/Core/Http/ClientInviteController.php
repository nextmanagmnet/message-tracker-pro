<?php

namespace App\Modules\Core\Http;

use App\Models\Client;
use App\Modules\Core\Access;
use App\Modules\Core\Invites;
use App\Modules\Core\TeamAccess;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Edge function client-invite. Body: {action: create, clientId, email} | {action: revoke, inviteId}.
// Agency owners, or admins holding "clients", invite a client's own login (tied to exactly one client).
class ClientInviteController
{
    public function __invoke(Request $request)
    {
        $body = $request->json()->all();
        $action = $body['action'] ?? null;
        $invite = null;
        if ($action === 'create') {
            $client = Str::isUuid($body['clientId'] ?? '') ? Client::find($body['clientId']) : null;
            $agencyId = $client?->agency_id;
        } elseif ($action === 'revoke') {
            $invite = Str::isUuid($body['inviteId'] ?? '') ? DB::table('client_invites')->where('id', $body['inviteId'])->first() : null;
            $agencyId = $invite?->agency_id;
        } else {
            return response()->json(['error' => 'Unknown action'], 400);
        }
        if (! $agencyId) {
            return response()->json(['error' => 'Not found'], 404);
        }
        $user = $request->user();
        Access::agencyPermission($user, $agencyId);

        if ($action === 'revoke') {
            if ($invite->accepted_at) {
                return response()->json(['error' => 'This invite was already accepted'], 409);
            }
            DB::table('client_invites')->where('id', $invite->id)->delete();
            Invites::dropUnusedLogin(strtolower($invite->email));

            return response()->json(['success' => true]);
        }

        $email = TeamAccess::email($body['email'] ?? null);
        if (Invites::emailTaken($email)) {
            return response()->json(['error' => 'That email already has a WOB account. Use a different email for the client.'], 409);
        }
        try {
            return DB::transaction(function () use ($agencyId, $client, $email, $user, $request) {
                $id = (string) Str::uuid();
                DB::table('client_invites')->insert([
                    'id' => $id, 'agency_id' => $agencyId, 'client_id' => $client->id, 'email' => $email,
                    'created_by' => $user->id, 'created_at' => now(),
                ]);

                return response()->json(['success' => true, 'inviteId' => $id, 'link' => Invites::createLogin($email, $request)]);
            });
        } catch (QueryException) {
            return response()->json(['error' => 'An invite for that email is already pending'], 409);
        }
    }
}
