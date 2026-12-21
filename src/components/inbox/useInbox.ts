import { useCallback, useEffect, useState } from "react";
import { cleanMessage } from "@/lib/messageText";
import type { DateRange } from "@/components/dashboard/dateRange";
import { api } from "@/lib/api";
import { invokeFn, type Lead } from "@/components/leads/shared";
import type { ChatTimes } from "@/lib/replyTime";

export type AgentStatus = "off" | "ai_active" | "handed_off" | "opted_out";

export type InboxChat = ChatTimes & {
  id: string;
  agent_status: AgentStatus;
  lead: Lead;
  preview: string;
};

export type Member = { userId: string; name: string; email: string | null };

type Raw = ChatTimes & {
  id: string;
  agent_status: AgentStatus;
};

export const LIST_CAP = 500;

/** Chats active in the range (with lead + last message), chats started in the range (for stats), and the team. */
export function useInbox(clientId: string | undefined, range: DateRange) {
  const [chats, setChats] = useState<InboxChat[]>([]);
  const [started, setStarted] = useState<ChatTimes[]>([]);
  const [members, setMembers] = useState<Member[]>([]);
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);

  const load = useCallback(
    async (silent = false) => {
      if (!clientId) {
        setChats([]);
        setStarted([]);
        setLoading(false);
        return;
      }
      if (!silent) setLoading(true);
      try {
        const q = `from=${encodeURIComponent(range.from.toISOString())}&to=${encodeURIComponent(range.to.toISOString())}`;
        const r = await api.get<{ chats: (Raw & { lead: Lead; last_message_text: string | null })[]; started: ChatTimes[] }>(
          `clients/${clientId}/inbox?${q}`,
        );
        setFailed(false);
        setChats(
          r.chats.map(({ lead, last_message_text, ...c }) => ({
            ...c,
            lead,
            preview: cleanMessage(last_message_text ?? lead.first_message),
          })),
        );
        setStarted(r.started);
      } catch {
        setFailed(true);
      }
      setLoading(false);
    },
    [clientId, range],
  );

  useEffect(() => {
    load();
    // Quiet refresh so new messages and assignments by teammates show up.
    const id = setInterval(() => load(true), 15_000);
    return () => clearInterval(id);
  }, [load]);

  useEffect(() => {
    setMembers([]);
    if (!clientId) return;
    let live = true;
    invokeFn<{ members: Member[] }>("inbox-actions", { action: "team", clientId })
      .then((r) => live && setMembers(r.members))
      .catch((e) => console.error("inbox team load failed", e));
    return () => {
      live = false;
    };
  }, [clientId]);

  return { chats, started, members, loading, failed, reload: load };
}
