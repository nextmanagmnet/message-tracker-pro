<?php

namespace App\Modules\Leads\Http;

use App\Models\AgencyMember;
use App\Models\Client;
use App\Models\User;
use App\Modules\Core\Access;
use App\Modules\Leads\Models\Conversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// POST api/inbox-actions: team inbox. Body: { action: "team", clientId } | { action: "assign", conversationId, userId: string|null }.
// Owners/admins assign anyone on the agency staff; any staff member may take a chat or drop their own.
class InboxController
{
    public function __invoke(Request $r): JsonResponse
    {
        return match ($r->input('action')) {
            'team' => $this->team($r),
            'assign' => $this->assign($r),
            default => response()->json(['error' => 'Unknown action'], 400),
        };
    }

    private function team(Request $r): JsonResponse
    {
        $client = Access::client($r->user(), $r->input('clientId'));
        // Client users get an empty list (the staff list is not theirs to see).
        if (! $r->user()->inAgency($client->agency_id)) {
            return response()->json(['members' => []]);
        }
        $members = AgencyMember::where('agency_id', $client->agency_id)->where('role', '<>', 'client')->orderBy('created_at')->get()
            ->map(fn ($m) => User::find($m->user_id))->filter()
            ->map(fn ($u) => ['userId' => $u->id, 'name' => $u->name ?: $u->email, 'email' => $u->email])->values();

        return response()->json(['members' => $members]);
    }

    private function assign(Request $r): JsonResponse
    {
        $convId = $r->input('conversationId');
        $userId = $r->input('userId');
        if (! is_string($convId) || $convId === '') {
            return response()->json(['error' => 'conversationId is required'], 400);
        }
        if ($userId !== null && (! is_string($userId) || $userId === '')) {
            return response()->json(['error' => 'Invalid userId'], 400);
        }
        $conv = preg_match('/^[0-9a-f-]{36}$/i', $convId) ? Conversation::find($convId) : null;
        if (! $conv) {
            return response()->json(['error' => 'Conversation not found'], 404);
        }
        $client = Access::client($r->user(), $conv->client_id);
        $me = $r->user()->id;
        // Staff roles (never 'client') of the caller and the assignee in this agency.
        $role = fn (string $id) => AgencyMember::where('user_id', $id)->where('agency_id', $client->agency_id)->where('role', '<>', 'client')->value('role');
        $callerRole = $role($me);
        $canManage = in_array($callerRole, ['owner', 'admin'], true);
        if (! ($canManage || ($callerRole !== null && ($userId === $me || ($userId === null && $conv->assigned_to === $me))))) {
            return response()->json(['error' => 'You can only assign chats to yourself'], 403);
        }
        if ($userId !== null && ! (preg_match('/^[0-9a-f-]{36}$/i', $userId) && $role($userId))) {
            return response()->json(['error' => "That person isn't on this team"], 400);
        }
        $conv->update(['assigned_to' => $userId, 'assigned_at' => $userId ? now() : null]);

        return response()->json(['success' => true, 'assignedTo' => $userId]);
    }
}
