"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import Link from "next/link";
import { useDeferredValue, useState } from "react";
import { problemMessage, rawApi } from "@/lib/api";
import { buttonPrimary, inputClass } from "@/components/Field";
import { PR_STATUS, PurchaseRequestForm, money, natureOf, type DossierQuote, type PurchaseRequest, type QuoteLineBudget } from "@/components/PurchaseRequestForm";
import { useServiceCatalog } from "@/components/ServiceCatalog";
import { useCan } from "@/stores/auth";

const FILTERS: [string, string][] = [["", "Toutes"], ["draft", "Brouillons"], ["submitted", "Soumises"], ["in_approval", "En approbation"], ["approved", "Validées"], ["refused", "Refusées"]];

/** Demandes d'achat de tous les dossiers : l'agent demande, Odoo valide (étape 29, D14). */
export default function PurchaseRequestsPage() {
  const queryClient = useQueryClient();
  const canCreate = useCan("purchase_requests.create");
  const canSubmit = useCan("purchase_requests.submit");
  const canDelete = useCan("purchase_requests.delete");
  const [status, setStatus] = useState("");
  const [search, setSearch] = useState("");
  const [open, setOpen] = useState(false);
  const [dossierSearch, setDossierSearch] = useState("");
  const deferredSearch = useDeferredValue(dossierSearch.trim());
  const [pickerOpen, setPickerOpen] = useState(false);
  const [pickerIndex, setPickerIndex] = useState(0);
  const [error, setError] = useState<string | null>(null);
  const catalog = useServiceCatalog();

  const { data, isLoading } = useQuery({
    queryKey: ["purchase-requests", "all", status, search],
    queryFn: async () => {
      const { data: r } = await rawApi.GET("/v1/purchase-requests", {
        params: { query: { ...(status ? { status } : {}), ...(search ? { search } : {}) } },
      });
      return (r as { data: PurchaseRequest[] }).data;
    },
  });
  // Recherche côté serveur (référence ou client) : la liste complète dépasse une page.
  const { data: shipments } = useQuery({
    queryKey: ["shipments", "picker", deferredSearch],
    enabled: canCreate && open,
    placeholderData: (previous) => previous,
    queryFn: async () => {
      const { data: r } = await rawApi.GET("/v1/shipments", {
        params: { query: { per_page: 100, sort: "-reference", ...(deferredSearch ? { "filter[search]": deferredSearch } : {}) } },
      });
      return (r as { data: { id: string; reference: string; client: { name: string | null } | null }[] }).data;
    },
  });
  // Dérivé du texte saisi et des résultats : une référence complète sélectionne le dossier, même si les résultats arrivent après la frappe.
  const dossierId = (shipments ?? []).find((s) => s.reference.toLowerCase() === dossierSearch.trim().toLowerCase())?.id ?? "";
  // Suggestions pendant la frappe : les résultats serveur déjà reçus, filtrés tout de suite côté client sur la référence ou le client.
  const needle = dossierSearch.trim().toLowerCase();
  const suggestions = (shipments ?? [])
    .filter((s) => needle === "" || s.reference.toLowerCase().includes(needle) || (s.client?.name ?? "").toLowerCase().includes(needle))
    .slice(0, 10);
  const pickDossier = (reference: string) => { setDossierSearch(reference); setPickerOpen(false); };
  const { data: dossier } = useQuery({
    queryKey: ["purchase-requests", dossierId],
    enabled: dossierId !== "",
    queryFn: async () => {
      const { data: r } = await rawApi.GET(`/v1/shipments/${dossierId}/purchase-requests`);
      return r as { data: PurchaseRequest[]; quote_lines: QuoteLineBudget[]; quote: DossierQuote | null };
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
    <div className="flex flex-col gap-4">
      <div className="flex items-start">
        <div>
          <h1 className="text-xl font-bold">Demandes d&apos;achat</h1>
          <p className="text-[13px] text-ink-3">Débours à engager sur les dossiers, validés dans Odoo par le responsable financier et la gérante.</p>
        </div>
        {canCreate && (
          <button onClick={() => setOpen((v) => !v)} className={`ml-auto ${buttonPrimary}`}>
            {open ? "Fermer" : "+ Demande"}
          </button>
        )}
      </div>

      {open && canCreate && (
        <div className="flex flex-col gap-3 rounded-xl border border-line bg-surface p-5 shadow-sm">
          <div>
            <label className="text-[10px] uppercase tracking-wider text-ink-3">Dossier</label>
            <div className="relative mt-1 max-w-sm">
              <input value={dossierSearch} placeholder="Référence ou client…" autoComplete="off" className={`${inputClass} mono`}
                onChange={(e) => { setDossierSearch(e.target.value); setPickerOpen(true); setPickerIndex(0); }}
                onFocus={() => setPickerOpen(true)}
                onBlur={() => setPickerOpen(false)}
                onKeyDown={(e) => {
                  if (!pickerOpen) return;
                  if (e.key === "ArrowDown") { e.preventDefault(); setPickerIndex((i) => Math.min(i + 1, suggestions.length - 1)); }
                  if (e.key === "ArrowUp") { e.preventDefault(); setPickerIndex((i) => Math.max(i - 1, 0)); }
                  if (e.key === "Enter" && suggestions[pickerIndex]) { e.preventDefault(); pickDossier(suggestions[pickerIndex].reference); }
                  if (e.key === "Escape") setPickerOpen(false);
                }} />
              {pickerOpen && dossierId === "" && suggestions.length > 0 && (
                <ul className="absolute z-20 mt-1 max-h-64 w-full overflow-y-auto rounded-lg border border-line bg-surface py-1 shadow-lg">
                  {suggestions.map((s, index) => (
                    <li key={s.id}>
                      <button type="button" onMouseDown={(e) => { e.preventDefault(); pickDossier(s.reference); }}
                        className={`flex w-full items-baseline gap-2 px-3 py-1.5 text-left text-[13px] ${index === pickerIndex ? "bg-sea/10" : "hover:bg-paper"}`}>
                        <span className="mono font-semibold text-sea">{s.reference}</span>
                        <span className="truncate text-ink-2">{s.client?.name ?? ""}</span>
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </div>
          {dossierId && dossier
            ? <PurchaseRequestForm shipmentId={dossierId} quoteLines={dossier.quote_lines} quoted={dossier.quote !== null} onSaved={() => { setOpen(false); setDossierSearch(""); invalidate(); }} />
            : <p className="text-[13px] text-ink-3">Tapez la référence ou le client, puis choisissez le dossier : la demande vise une ligne de sa cotation acceptée, ou une nature du catalogue si le dossier est repris sans cotation.</p>}
        </div>
      )}

      <div className="flex flex-wrap items-center gap-2">
        {FILTERS.map(([value, label]) => (
          <button
            key={value}
            onClick={() => setStatus(value)}
            className={`rounded-full border px-3.5 py-1 text-xs font-semibold ${status === value ? "border-ink bg-ink text-paper" : "border-line-strong text-ink-2 hover:bg-surface"}`}
          >
            {label}
          </button>
        ))}
        <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Rechercher un libellé…" className={`${inputClass} ml-auto max-w-xs`} />
      </div>

      {error && <p className="rounded-lg bg-crit-soft px-3 py-2 text-xs text-crit">{error}</p>}

      <div className="overflow-x-auto rounded-xl border border-line bg-surface shadow-sm">
        <table className="w-full text-[13px]">
          <thead>
            <tr className="border-b border-line text-left text-[10px] uppercase tracking-wider text-ink-3">
              <th className="px-4 py-2.5">Dossier</th>
              <th className="px-4 py-2.5">Libellé</th>
              <th className="px-4 py-2.5">Fournisseur</th>
              <th className="px-4 py-2.5 text-right">Montant HT</th>
              <th className="px-4 py-2.5">Pièces</th>
              <th className="px-4 py-2.5">Statut</th>
              <th className="px-4 py-2.5" />
            </tr>
          </thead>
          <tbody>
            {isLoading && <tr><td colSpan={7} className="px-4 py-8 text-center text-ink-3">Chargement…</td></tr>}
            {!isLoading && (data?.length ?? 0) === 0 && <tr><td colSpan={7} className="px-4 py-8 text-center text-ink-3">Aucune demande d&apos;achat.</td></tr>}
            {data?.map((r) => {
              const [label, tone] = PR_STATUS[r.status] ?? PR_STATUS.draft!;
              const nature = natureOf(r, catalog.items);
              return (
                <tr key={r.id} className="border-b border-line last:border-0 hover:bg-sea/5">
                  <td className="mono px-4 py-2.5">
                    {r.shipment ? <Link href={`/shipments/${r.shipment.id}`} className="font-semibold text-sea hover:underline">{r.shipment.reference}</Link> : "—"}
                  </td>
                  <td className="px-4 py-2.5">
                    {r.label}
                    {nature && <span className="ml-1.5 text-[11px] text-ink-3">· {nature}</span>}
                  </td>
                  <td className="px-4 py-2.5 text-ink-2">{r.supplier?.name ?? "—"}</td>
                  <td className="mono px-4 py-2.5 text-right font-semibold">{money(Number(r.amount), r.currency_code)}</td>
                  <td className="mono px-4 py-2.5">{r.proofs.length}</td>
                  <td className="px-4 py-2.5">
                    <span className={`rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${tone}`}>{label}</span>
                    {r.odoo_name && <span className="mono ml-1.5 text-[11px] text-ink-3">{r.odoo_name}</span>}
                    {r.refusal_reason && <div className="mt-1 text-[11px] text-crit">{r.refusal_reason}</div>}
                  </td>
                  <td className="px-4 py-2.5">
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
