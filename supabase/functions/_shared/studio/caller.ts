import { createClient } from "npm:@supabase/supabase-js@2";

// studio_reserve_credits checks auth.uid(), so it must run as the signed-in caller.
// The service client that authorizeAgencyAdmin returns has no uid and would always be refused.
export function callerClient(req: Request) {
  return createClient(Deno.env.get("SUPABASE_URL")!, Deno.env.get("SUPABASE_ANON_KEY")!, {
    global: { headers: { Authorization: req.headers.get("Authorization") ?? "" } },
  });
}
