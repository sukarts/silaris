"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useState } from "react";
import { problemMessage, rawApi } from "@/lib/api";
import Link from "next/link";
import { PR_STATUS, PurchaseRequestForm, money, natureOf, requestedBy, type DossierQuote, type PurchaseRequest, type QuoteLineBudget } from "@/components/PurchaseRequestForm";
import { useServiceCatalog } from "@/components/ServiceCatalog";
import { useCan } from "@/stores/auth";

const QUOTE_STATUS: Record<string, string> = { draft: "brouillon", sent: "envoyé", accepted: "accepté", rejected: "refusé", expired: "expiré" };

/** Demandes d'achat du dossier et reste disponible par ligne cotée (D14, D15), avenants compris (D16). */
export function PurchaseRequestsCard({ shipmentId }: { shipmentId: string }) {
  const queryClient = useQueryClient();
  const canCreate = useCan("purchase_requests.create");
  const canSubmit = useCan("purchase_requests.submit");
  const canDelete = useCan("purchase_requests.delete");
  const [open, setOpen] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const catalog = useServiceCatalog();

  const key = ["purchase-requests", shipmentId];
  const { data } = useQuery({
    queryKey: key,
    queryFn: async () => {
      const { data: r } = await rawApi.GET(`/v1/shipments/${shipmentId}/purchase-requests`);
      return r as { data: PurchaseRequest[]; quote_lines: QuoteLineBudget[]; quote: DossierQuote | null; amendments: DossierQuote[] };
    },
  });
  const invalidate = () => queryClient.invalidateQueries({ queryKey: ["purchase-requests"] });

  const submit = useMutation({
    mutationFn: async (id: string) => { const { error: problem } = await rawApi.POST(`/v1/purchase-requests/${id}/submit`); if (problem) throw problem; },
    onSuccess: () => { setError(null); invalidate(); },
    onError: (problem) => setError(problemMessage(problem)),
  });
  const remove = useMutation({
    mutationFn: async (id: string) => { const { error: problem } = await rawApi.DELETE(`/v1/purchase-requests/${id}`); if (problem) throw problem; },
    onSuccess: () => { setError(null); invalidate(); },
    onError: (problem) => setError(problemMessage(problem)),
  });

  return (
    <div className="rounded-xl border border-line bg-surface shadow-sm">
      <div className="flex items-center border-b border-line px-4 py-3">
        <span className="text-[13px] font-bold">Demandes d&apos;achat</span>
        {canCreate && (
          <button onClick={() => setOpen((v) => !v)} className="ml-auto text-xs font-semibold text-sea hover:underline">
            {open ? "Fermer" : "+ Demande"}
          </button>
        )}
      </div>

      {data?.quote && (
        <p className="border-b border-line px-4 py-2 text-[12px] text-ink-2">
          Cotation <Link href={`/quotes/${data.quote.id}`} className="mono font-semibold text-sea hover:underline">{data.quote.number}</Link>
          {data.amendments.length > 0 && (
            <> · avenants :{" "}
              {data.amendments.map((a, i) => (
                <span key={a.id}>
                  {i > 0 && ", "}
                  <Link href={`/quotes/${a.id}`} className="mono font-semibold text-sea hover:underline">{a.number}</Link>
                  <span className="text-ink-3"> ({QUOTE_STATUS[a.status] ?? a.status})</span>
                </span>
              ))}
            </>
          )}
          {data.amendments.length === 0 && <span className="text-ink-3"> · un frais imprévu passe par un avenant de cotation, jamais hors cotation.</span>}
        </p>
      )}

      {data && data.quote === null && (
        <p className="border-b border-line px-4 py-2 text-[12px] text-ink-2">
          Dossier repris d&apos;Odoo, sans cotation SILARIS
          <span className="text-ink-3"> · la nature du débours se choisit au catalogue, le montant est libre, les pièces PDF restent obligatoires.</span>
        </p>
      )}

      {(data?.quote_lines.length ?? 0) > 0 && (
        <table className="w-full border-b border-line text-[12px]">
          <thead>
            <tr className="text-left text-[10px] uppercase tracking-wider text-ink-3">
              <th className="px-4 py-2">Ligne cotée</th>
              <th className="px-4 py-2 text-right">Coût coté</th>
              <th className="px-4 py-2 text-right">Demandé</th>
              <th className="px-4 py-2 text-right">Reste</th>
            </tr>
          </thead>
          <tbody>
            {data?.quote_lines.map((l) => (
              <tr key={l.id} className="border-t border-line">
                <td className="px-4 py-1.5">
                  {l.description}
                  {l.amendment && <span className="mono ml-1.5 text-[10px] text-ink-3">{l.quote_number}</span>}
                </td>
                <td className="mono px-4 py-1.5 text-right">{l.quoted_cost === null ? "—" : money(l.quoted_cost, l.currency_code)}</td>
                <td className="mono px-4 py-1.5 text-right">{money(l.requested, l.currency_code)}</td>
                <td className={`mono px-4 py-1.5 text-right font-semibold ${l.remaining !== null && l.remaining <= 0 ? "text-crit" : ""}`}>
                  {l.remaining === null ? "—" : money(l.remaining, l.currency_code)}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {open && canCreate && data && (
        <div className="border-b border-line bg-paper/40 p-4">
          <PurchaseRequestForm shipmentId={shipmentId} quoteLines={data.quote_lines} quoted={data.quote !== null} onSaved={() => { setOpen(false); invalidate(); }} />
        </div>
      )}

      {error && <p className="mx-4 mt-3 rounded-lg bg-crit-soft px-3 py-2 text-xs text-crit">{error}</p>}

      <div className="overflow-x-auto">
        <table className="w-full text-[13px]">
          <thead>
            <tr className="border-b border-line text-left text-[10px] uppercase tracking-wider text-ink-3">
              <th className="px-4 py-2">Libellé</th>
              <th className="px-4 py-2">Fournisseur</th>
              <th className="px-4 py-2 text-right">Montant HT</th>
              <th className="px-4 py-2">Pièces</th>
              <th className="px-4 py-2">Statut</th>
              <th className="px-4 py-2" />
            </tr>
          </thead>
          <tbody>
            {(data?.data.length ?? 0) === 0 && <tr><td colSpan={6} className="px-4 py-6 text-center text-ink-3">Aucune demande d&apos;achat.</td></tr>}
            {data?.data.map((r) => {
              const [label, tone] = PR_STATUS[r.status] ?? PR_STATUS.draft!;
              const nature = natureOf(r, catalog.items);
              return (
                <tr key={r.id} className="border-b border-line last:border-0">
                  <td className="px-4 py-2">
                    {r.label}
                    {nature && <span className="ml-1.5 text-[11px] text-ink-3">· {nature}</span>}
                    <div className="text-[11px] text-ink-3">{requestedBy(r)}</div>
                  </td>
                  <td className="px-4 py-2 text-ink-2">{r.supplier?.name ?? "—"}</td>
                  <td className="mono px-4 py-2 text-right font-semibold">{money(Number(r.amount), r.currency_code)}</td>
                  <td className="mono px-4 py-2">{r.proofs.length}</td>
                  <td className="px-4 py-2">
                    <span className={`rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${tone}`}>{label}</span>
                    {r.odoo_name && <span className="mono ml-1.5 text-[11px] text-ink-3">{r.odoo_name}</span>}
                    {r.refusal_reason && <div className="mt-1 text-[11px] text-crit">{r.refusal_reason}</div>}
                  </td>
                  <td className="px-4 py-2">
                    <div className="flex items-center justify-end gap-3">
                      {r.status === "draft" && canSubmit && r.proofs.length > 0 && (
                        <button onClick={() => submit.mutate(r.id)} disabled={submit.isPending} className="text-xs font-semibold text-sea hover:underline">Soumettre</button>
                      )}
                      {r.status === "draft" && canDelete && (
                        <button onClick={() => remove.mutate(r.id)} disabled={remove.isPending} className="text-xs font-semibold text-crit hover:underline">Supprimer</button>
                      )}
                    </div>
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
    </div>
  );
}
