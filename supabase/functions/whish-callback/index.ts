import { serviceClient } from "../_shared/auth.ts";
import { settleWhish, whishConfig } from "../_shared/whish.ts";

// Whish calls this by GET (?externalId=...) after each payment attempt. No auth: the request itself proves
// nothing, so settleWhish asks Whish's status API before crediting. Always answer 200 once handled, as Whish asks.
// ponytail: no source-IP allowlist (Whish sends from fixed IPs); add one if callback spam becomes a cost problem.
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

Deno.serve(async (req) => {
  const id = new URL(req.url).searchParams.get("externalId") ?? "";
  if (!UUID.test(id)) return new Response("bad externalId", { status: 400 });
  try {
    const status = await settleWhish(serviceClient(), whishConfig((k) => Deno.env.get(k)), id);
    return new Response(status ?? "unknown", { status: 200 });
  } catch (e) {
    console.error("whish-callback error", id, e);
    return new Response("error", { status: 500 }); // the wallet page re-checks on return, so nothing is lost
  }
});
