"use client";

import { useQuery } from "@tanstack/react-query";
import Link from "next/link";
import { useState } from "react";
import { rawApi } from "@/lib/api";
import { StatusPill } from "@/components/StatusPill";
import { useAuth } from "@/stores/auth";

interface DashboardPayload {
  kpis: {
    active_shipments: number;
    import: number;
    export: number;
    road: number;
    containers_active: number;
    delays: number;
    missing_documents: number;
  };
  volumes: { month: string; import: number; export: number; road: number }[];
  alerts: { severity: "critical" | "warning" | "info"; title: string; context: string; shipment_id: string }[];
  recent_shipments: {
    id: string;
    reference: string;
    mode: string;
    status: string;
    client_name: string;
    origin_locode: string;
    destination_locode: string;
    eta: string | null;
    is_delayed: boolean;
    agent_name: string;
  }[];
}

const MODE_LABEL: Record<string, string> = {
  sea_fcl: "🚢 FCL",
  sea_lcl: "🚢 LCL",
  air: "✈ Aérien",
  road: "🚛 Terrestre",
  multimodal: "⛓ Multi",
};

const MONTH_LABEL = ["Jan", "Fév", "Mar", "Avr", "Mai", "Juin", "Juil", "Août", "Sep", "Oct", "Nov", "Déc"];
const PERIODS = [6, 12, 24];

type Period = { months: number } | { from: string; to: string };

/** Mois au format du champ natif (AAAA-MM), décalé de `delta` mois. */
function monthValue(delta = 0): string {
  const d = new Date();
  d.setDate(1);
  d.setMonth(d.getMonth() + delta);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}`;
}

/** Au-delà de 12 mois, un libellé par trimestre ; janvier porte l'année. */
function monthLabel(month: string, dense: boolean): string {
  const index = Number(month.slice(5)) - 1;
  if (dense && index % 3 !== 0) return "";
  return index === 0 ? `${MONTH_LABEL[0]} ${month.slice(2, 4)}` : (MONTH_LABEL[index] ?? "");
}

export default function DashboardPage() {
  const user = useAuth((state) => state.user);
  const [period, setPeriod] = useState<Period>({ months: 6 });
  const custom = "from" in period;
  // Période libre : on n'interroge qu'une fois les deux mois saisis et dans l'ordre.
  const query: Period | null = custom ? (period.from && period.to && period.from <= period.to ? period : null) : period;
  const { data, isLoading } = useQuery({
    queryKey: ["dashboard", query],
    enabled: query !== null,
    refetchInterval: 60_000,
    placeholderData: (previous) => previous,
    queryFn: async () => {
      const { data: response } = await rawApi.GET("/v1/dashboard", { params: { query: query ?? { months: 6 } } });
      return response as DashboardPayload;
    },
  });

  const kpis = data?.kpis;
  const maxVolume = Math.max(1, ...(data?.volumes.map((v) => v.import + v.export + v.road) ?? [1]));

  const cards = [
    { label: "Dossiers actifs", value: kpis?.active_shipments, sub: `${kpis?.import ?? 0} import · ${kpis?.export ?? 0} export · ${kpis?.road ?? 0} terrestre`, tone: "" },
    { label: "Conteneurs actifs", value: kpis?.containers_active, sub: "affectations en cours", tone: "" },
    { label: "Retards détectés", value: kpis?.delays, sub: "vs ETA initiale", tone: kpis?.delays ? "text-crit" : "" },
    { label: "Docs manquants", value: kpis?.missing_documents, sub: "dossiers ouverts", tone: kpis?.missing_documents ? "text-warn" : "" },
  ];

  return (
    <div className="flex flex-col gap-5">
      <div>
        <h1 className="text-xl font-bold">Bonjour {user?.first_name}</h1>
        <p className="text-[13px] text-ink-3">
          {isLoading ? "Chargement…" : `${data?.alerts.length ?? 0} alerte(s) à traiter`}
        </p>
      </div>

      <div className="grid grid-cols-2 gap-3.5 md:grid-cols-3 xl:grid-cols-5">
        {cards.map((card) => (
          <div key={card.label} className="rounded-xl border border-line bg-surface px-4 py-3.5 shadow-sm">
            <div className="text-[11px] uppercase tracking-wider text-ink-3">{card.label}</div>
            <div className={`mono mt-1 text-2xl font-bold ${card.tone}`}>{card.value ?? "…"}</div>
            <div className="mt-0.5 text-xs text-ink-3">{card.sub}</div>
          </div>
        ))}
      </div>

      <div className="grid gap-3.5 xl:grid-cols-[1.6fr_1fr]">
        {/* Volumes */}
        <div className="rounded-xl border border-line bg-surface shadow-sm">
          <div className="flex items-center border-b border-line px-4 py-3">
            <h2 className="text-[13px] font-bold">Volumes import / export / terrestre</h2>
            <div className="ml-auto flex items-center gap-2">
              <select value={custom ? "custom" : period.months} aria-label="Période des volumes"
                onChange={(e) => setPeriod(e.target.value === "custom" ? { from: monthValue(-11), to: monthValue() } : { months: Number(e.target.value) })}
                className="rounded-lg border border-line bg-surface px-2 py-1 text-xs text-ink-2">
                {PERIODS.map((p) => <option key={p} value={p}>{p} derniers mois</option>)}
                <option value="custom">Période personnalisée</option>
              </select>
              {custom && (
                <>
                  <input type="month" value={period.from} max={period.to || undefined} aria-label="Du mois" onChange={(e) => setPeriod({ ...period, from: e.target.value })}
                    className="rounded-lg border border-line bg-surface px-2 py-1 text-xs text-ink-2" />
                  <span className="text-xs text-ink-3">→</span>
                  <input type="month" value={period.to} min={period.from || undefined} aria-label="Au mois" onChange={(e) => setPeriod({ ...period, to: e.target.value })}
                    className="rounded-lg border border-line bg-surface px-2 py-1 text-xs text-ink-2" />
                </>
              )}
            </div>
          </div>
          <div className="p-4">
            <div className="flex h-40 items-end gap-3" role="img" aria-label="Histogramme des volumes par mois">
              {data?.volumes.map((volume) => {
                const total = volume.import + volume.export + volume.road;
                return (
                  <div key={volume.month} className="flex h-full flex-1 flex-col justify-end gap-0.5">
                    {volume.import > 0 && (
                      <div className="rounded-t-sm bg-accent" style={{ height: `${(volume.import / maxVolume) * 100}%` }} title={`Import: ${volume.import}`} />
                    )}
                    {volume.export > 0 && (
                      <div className={`bg-sea ${volume.import === 0 ? "rounded-t-sm" : ""}`} style={{ height: `${(volume.export / maxVolume) * 100}%` }} title={`Export: ${volume.export}`} />
                    )}
                    {volume.road > 0 && (
                      <div className={`bg-ok ${volume.import === 0 && volume.export === 0 ? "rounded-t-sm" : ""}`} style={{ height: `${(volume.road / maxVolume) * 100}%` }} title={`Terrestre: ${volume.road}`} />
                    )}
                    {total === 0 && <div className="h-px bg-line" />}
                    <span className="h-4 whitespace-nowrap pt-1 text-center text-[10px] text-ink-3">{monthLabel(volume.month, (data?.volumes.length ?? 0) > 12)}</span>
                  </div>
                );
              })}
            </div>
            <div className="flex gap-4 pt-3 text-[11px] text-ink-2">
              <span className="flex items-center gap-1.5"><i className="size-2 rounded-sm bg-accent" /> Import</span>
              <span className="flex items-center gap-1.5"><i className="size-2 rounded-sm bg-sea" /> Export</span>
              <span className="flex items-center gap-1.5"><i className="size-2 rounded-sm bg-ok" /> Terrestre</span>
            </div>
          </div>
        </div>

        {/* Alertes */}
        <div className="rounded-xl border border-line bg-surface shadow-sm">
          <div className="flex items-center border-b border-line px-4 py-3">
            <h2 className="text-[13px] font-bold">Alertes</h2>
          </div>
          <div className="flex flex-col gap-2 p-4">
            {data?.alerts.length === 0 && <p className="py-4 text-center text-xs text-ink-3">Aucune alerte — tout est sous contrôle ✓</p>}
            {data?.alerts.map((alert, index) => (
              <div
                key={index}
                className={`flex items-start gap-2.5 rounded-lg px-3 py-2.5 text-[13px] ${
                  alert.severity === "critical" ? "bg-crit-soft" : alert.severity === "warning" ? "bg-warn-soft" : "bg-sea-soft"
                }`}
              >
                <span>{alert.severity === "critical" ? "⛔" : "⚠"}</span>
                <div>
                  <div className="text-xs font-bold">{alert.title}</div>
                  <div className="mono text-[11px] text-ink-2">{alert.context}</div>
                </div>
              </div>
            ))}
          </div>
        </div>
      </div>

      {/* Dossiers récents */}
      <div className="rounded-xl border border-line bg-surface shadow-sm">
        <div className="flex items-center border-b border-line px-4 py-3">
          <h2 className="text-[13px] font-bold">Dossiers récents</h2>
          <Link href="/shipments" className="ml-auto text-xs font-semibold text-sea hover:underline">
            Tous les dossiers →
          </Link>
        </div>
        <div className="overflow-x-auto">
          <table className="w-full border-collapse text-[13px]">
            <thead>
              <tr className="border-b border-line text-left text-[10px] uppercase tracking-wider text-ink-3">
                <th className="px-3 py-2">Référence</th>
                <th className="px-3 py-2">Client</th>
                <th className="px-3 py-2">Mode</th>
                <th className="px-3 py-2">Trajet</th>
                <th className="px-3 py-2">Statut</th>
                <th className="px-3 py-2">ETA</th>
                <th className="px-3 py-2">Agent</th>
              </tr>
            </thead>
            <tbody>
              {data?.recent_shipments.map((shipment) => (
                <tr key={shipment.id} className="border-b border-line last:border-0 hover:bg-sea/5">
                  <td className="mono px-3 py-2 font-semibold text-sea">{shipment.reference}</td>
                  <td className="px-3 py-2">{shipment.client_name}</td>
                  <td className="px-3 py-2 text-ink-2">{MODE_LABEL[shipment.mode] ?? shipment.mode}</td>
                  <td className="mono px-3 py-2 text-ink-2">{shipment.origin_locode} → {shipment.destination_locode}</td>
                  <td className="px-3 py-2">
                    {shipment.is_delayed ? (
                      <span className="inline-flex items-center gap-1.5 rounded-full bg-crit-soft px-2.5 py-0.5 text-[11px] font-semibold text-crit">
                        <span className="size-1.5 rounded-full bg-current" /> Retard
                      </span>
                    ) : (
                      <StatusPill status={shipment.status} />
                    )}
                  </td>
                  <td className="mono px-3 py-2">
                    {shipment.eta ? new Date(shipment.eta).toLocaleDateString("fr-FR", { day: "2-digit", month: "2-digit" }) : "—"}
                  </td>
                  <td className="px-3 py-2 text-ink-2">{shipment.agent_name}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}
