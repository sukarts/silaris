"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { useState } from "react";
import { useCan } from "@/stores/auth";
import { buttonPrimary } from "@/components/Field";
import { rawApi } from "@/lib/api";
import { StatusPill } from "@/components/StatusPill";

interface ListedShipment {
  id: string;
  reference: string;
  mode: string;
  direction: string;
  status: string;
  priority: string;
  client: { name: string };
  agent: { name: string };
  origin_locode: string;
  destination_locode: string;
  eta: string | null;
  is_delayed: boolean;
  missing_documents: number;
  closed_at: string | null;
}

/** Ouverts par défaut ; les clos se trient par date de clôture, les plus récents d'abord. */
const VIEWS = {
  open: { label: "Ouverts", noun: "dossiers ouverts", query: { sort: "-eta" } },
  closed: { label: "Clos", noun: "dossiers clos", query: { "filter[closed]": true, sort: "-closed_at" } },
  all: { label: "Tous", noun: "dossiers", query: { "filter[open]": false, sort: "-eta" } },
} as const;
type View = keyof typeof VIEWS;

const MODE_LABEL: Record<string, string> = {
  sea_fcl: "🚢 FCL",
  sea_lcl: "🚢 LCL",
  air: "✈ Aérien",
  road: "🚛 Terrestre",
  multimodal: "⛓ Multimodal",
};

export default function ShipmentsPage() {
  const canCreate = useCan("shipments.create");
  const [view, setView] = useState<View>("open");
  const { data, isLoading } = useQuery({
    queryKey: ["shipments", "list", view],
    placeholderData: (previous) => previous,
    queryFn: async () => {
      const { data: response } = await rawApi.GET("/v1/shipments", {
        params: { query: { per_page: 50, ...VIEWS[view].query } },
      });
      return response as { data: ListedShipment[] };
    },
  });

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-wrap items-start gap-3">
        <div>
          <h1 className="text-xl font-bold">Dossiers</h1>
          <p className="text-[13px] text-ink-3">{data?.data.length ?? "…"} {VIEWS[view].noun}</p>
        </div>
        <div role="tablist" aria-label="Dossiers ouverts ou clos" className="ml-auto flex rounded-lg border border-line bg-surface p-0.5 text-xs">
          {(Object.keys(VIEWS) as View[]).map((key) => (
            <button key={key} role="tab" type="button" aria-selected={view === key} onClick={() => setView(key)}
              className={`rounded-md px-3 py-1 font-semibold ${view === key ? "bg-sea text-white" : "text-ink-2 hover:bg-paper"}`}>
              {VIEWS[key].label}
            </button>
          ))}
        </div>
        {canCreate && (
          <Link href="/shipments/new" className={buttonPrimary}>
            + Nouveau dossier
          </Link>
        )}
      </div>
      <div className="overflow-x-auto rounded-xl border border-line bg-surface shadow-sm">
        <table className="w-full border-collapse text-[13px]">
          <thead>
            <tr className="border-b border-line text-left text-[10px] uppercase tracking-wider text-ink-3">
              <th className="px-3 py-2.5">Référence</th>
              <th className="px-3 py-2.5">Client</th>
              <th className="px-3 py-2.5">Mode</th>
              <th className="px-3 py-2.5">Trajet</th>
              <th className="px-3 py-2.5">Statut</th>
              <th className="px-3 py-2.5">ETA</th>
              <th className="px-3 py-2.5">Docs</th>
              <th className="px-3 py-2.5">Agent</th>
            </tr>
          </thead>
          <tbody>
            {isLoading && (
              <tr>
                <td colSpan={8} className="px-3 py-8 text-center text-ink-3">
                  Chargement…
                </td>
              </tr>
            )}
            {data?.data.map((shipment) => (
              <tr key={shipment.id} className="border-b border-line last:border-0 hover:bg-sea/5">
                <td className="mono px-3 py-2.5 font-semibold"><Link href={`/shipments/${shipment.id}`} className="text-sea hover:underline">{shipment.reference}</Link></td>
                <td className="px-3 py-2.5">{shipment.client.name}</td>
                <td className="px-3 py-2.5 text-ink-2">{MODE_LABEL[shipment.mode] ?? shipment.mode}</td>
                <td className="mono px-3 py-2.5 text-ink-2">
                  {shipment.origin_locode} → {shipment.destination_locode}
                </td>
                <td className="px-3 py-2.5">
                  {shipment.closed_at ? (
                    <>
                      <StatusPill status="closure" />
                      <span className="ml-1.5 text-[11px] text-ink-3">le {new Date(shipment.closed_at).toLocaleDateString("fr-FR", { day: "2-digit", month: "2-digit", year: "numeric" })}</span>
                    </>
                  ) : shipment.is_delayed ? <StatusPill status="delay" /> : <StatusPill status={shipment.status} />}
                </td>
                <td className="mono px-3 py-2.5">
                  {shipment.eta ? new Date(shipment.eta).toLocaleDateString("fr-FR", { day: "2-digit", month: "2-digit" }) : "—"}
                </td>
                <td className="px-3 py-2.5">
                  {shipment.missing_documents > 0 ? (
                    <span className="text-xs font-semibold text-warn">{shipment.missing_documents} manquant(s)</span>
                  ) : (
                    <span className="text-xs text-ok">✓</span>
                  )}
                </td>
                <td className="px-3 py-2.5 text-ink-2">{shipment.agent.name}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}
