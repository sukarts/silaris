"use client";

import { useMutation, useQuery } from "@tanstack/react-query";
import { useRef, useState } from "react";
import { problemMessage, rawApi } from "@/lib/api";
import { buttonPrimary, buttonSecondary, inputClass } from "@/components/Field";
import { ServiceCatalogDatalist, useServiceCatalog, type CatalogItem } from "@/components/ServiceCatalog";
import { useAuth } from "@/stores/auth";

export interface QuoteLineBudget {
  id: string;
  service_code: string;
  description: string;
  currency_code: string;
  quote_number: string;
  amendment: boolean;
  quoted_cost: number | null;
  requested: number;
  remaining: number | null;
}
export interface DossierQuote {
  id: string;
  number: string;
  status: string;
  total_amount?: string;
}
export interface PurchaseRequest {
  id: string;
  label: string;
  amount: string;
  currency_code: string;
  status: string;
  note: string | null;
  odoo_name: string | null;
  refusal_reason: string | null;
  supplier: { id: string; code: string; name: string } | null;
  shipment: { id: string; reference: string } | null;
  quote_line: { id: string; service_code: string; description: string } | null;
  service_code: string | null;
  proofs: { id: string; title: string }[];
  requester: { id: string; first_name: string; last_name: string } | null;
  submitted_at: string | null;
  created_at: string;
}

/** « Demandée par Awa Koné le 19/12/2026 à 14:32 » ; un brouillon dit « Préparée ». */
export function requestedBy(r: PurchaseRequest): string {
  const at = new Date(r.submitted_at ?? r.created_at);
  const who = r.requester ? `${r.requester.first_name} ${r.requester.last_name}` : "—";
  return `${r.submitted_at ? "Demandée" : "Préparée"} par ${who} le ${at.toLocaleDateString("fr-FR")} à ${at.toLocaleTimeString("fr-FR", { hour: "2-digit", minute: "2-digit" })}`;
}

export const PR_STATUS: Record<string, [string, string]> = {
  draft: ["Brouillon", "bg-paper text-ink-3"],
  submitted: ["Soumise", "bg-paper text-ink-2"],
  in_approval: ["En approbation", "bg-warn-soft text-warn"],
  approved: ["Validée", "bg-ok-soft text-ok"],
  refused: ["Refusée", "bg-crit-soft text-crit"],
};
export const money = (n: number, cur = "XOF") => `${new Intl.NumberFormat("fr-FR").format(Math.round(n))} ${cur}`;

/** Nature d'une demande : sa ligne cotée, sinon son poste du catalogue (dossier repris sans cotation). */
export function natureOf(r: PurchaseRequest, items: CatalogItem[]): string | null {
  return r.quote_line?.description ?? items.find((i) => i.code === r.service_code)?.label ?? r.service_code;
}

/**
 * Demande d'achat sur une ligne cotée du dossier (D15), pièces PDF obligatoires (D14).
 * Les pièces partent d'abord dans les documents du dossier, puis la demande se crée,
 * les rattache et, au choix, se soumet : rien n'est créé si une pièce ne passe pas.
 * Un dossier repris d'Odoo sans cotation SILARIS (`quoted` faux) prend la nature du débours au
 * catalogue des prestations, montant libre.
 */
export function PurchaseRequestForm({ shipmentId, quoteLines, quoted, onSaved }: { shipmentId: string; quoteLines: QuoteLineBudget[]; quoted: boolean; onSaved: () => void }) {
  const eligible = quoteLines.filter((l) => l.quoted_cost !== null);
  const [form, setForm] = useState({ quote_line_id: eligible[0]?.id ?? "", nature: "", supplier_id: "", label: "", amount: "", note: "" });
  const catalog = useServiceCatalog();
  const natureCode = catalog.resolve(form.nature)?.code;
  const [error, setError] = useState<string | null>(null);
  const filesRef = useRef<HTMLInputElement>(null);

  const { data: suppliers } = useQuery({
    queryKey: ["parties", "supplier"],
    queryFn: async () => {
      const { data: r } = await rawApi.GET("/v1/parties", { params: { query: { type: "supplier", per_page: 100 } } });
      return (r as { data: { id: string; name: string; code: string }[] }).data;
    },
  });

  const line = eligible.find((l) => l.id === form.quote_line_id);

  const save = useMutation({
    mutationFn: async (submit: boolean) => {
      const files = Array.from(filesRef.current?.files ?? []);
      if (submit && files.length === 0) throw { detail: "Joignez au moins une pièce justificative PDF." };

      const baseUrl = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8088/api";
      const documentIds: string[] = [];
      for (const file of files) {
        const body = new FormData();
        body.append("shipment_id", shipmentId);
        body.append("type", "purchase_proof");
        body.append("title", file.name);
        body.append("visibility", "internal");
        body.append("file", file);
        const response = await fetch(`${baseUrl}/v1/documents`, {
          method: "POST",
          headers: { Accept: "application/json", Authorization: `Bearer ${useAuth.getState().token ?? ""}` },
          body,
        });
        if (!response.ok) throw await response.json().catch(() => ({ detail: `Erreur HTTP ${response.status}` }));
        documentIds.push(((await response.json()) as { document: { id: string } }).document.id);
      }

      const { data, error: problem } = await rawApi.POST(`/v1/shipments/${shipmentId}/purchase-requests`, {
        body: {
          quote_line_id: quoted ? form.quote_line_id : null,
          service_code: quoted ? null : natureCode ?? null,
          supplier_id: form.supplier_id,
          label: form.label,
          amount: Number(form.amount) || 0,
          note: form.note || null,
        },
      });
      if (problem) throw problem;
      const id = (data as { id: string }).id;

      for (const documentId of documentIds) {
        const { error: attachProblem } = await rawApi.POST(`/v1/purchase-requests/${id}/proofs`, { body: { document_id: documentId } });
        if (attachProblem) throw attachProblem;
      }
      if (submit) {
        const { error: submitProblem } = await rawApi.POST(`/v1/purchase-requests/${id}/submit`);
        if (submitProblem) throw submitProblem;
      }
    },
    onSuccess: () => {
      setForm({ quote_line_id: eligible[0]?.id ?? "", nature: "", supplier_id: "", label: "", amount: "", note: "" });
      if (filesRef.current) filesRef.current.value = "";
      setError(null);
      onSaved();
    },
    onError: (problem) => setError(problemMessage(problem)),
  });

  if (quoted && eligible.length === 0) {
    return <p className="text-[13px] text-ink-3">Aucune ligne cotée avec un coût d&apos;achat sur ce dossier : actualisez la cotation (avenant) avant de demander un achat.</p>;
  }

  const ready = (quoted ? form.quote_line_id !== "" : natureCode !== undefined) && form.supplier_id !== "" && form.label.trim() !== "" && Number(form.amount) > 0;

  return (
    <form onSubmit={(e) => { e.preventDefault(); save.mutate(false); }} className="flex flex-col gap-3">
      <div className="grid gap-3 md:grid-cols-2">
        {quoted ? (
          <label className="flex flex-col gap-1 text-[11px] uppercase tracking-wider text-ink-3">
            Ligne cotée
            <select value={form.quote_line_id} onChange={(e) => setForm({ ...form, quote_line_id: e.target.value })} className={inputClass}>
              {eligible.map((l) => (
                <option key={l.id} value={l.id}>
                  {l.description} — reste {money(l.remaining ?? 0, l.currency_code)}
                </option>
              ))}
            </select>
          </label>
        ) : (
          <label className="flex flex-col gap-1 text-[11px] uppercase tracking-wider text-ink-3">
            Nature du débours
            <input required list="service-catalog" value={form.nature} onChange={(e) => setForm({ ...form, nature: e.target.value })} className={inputClass} placeholder="Acconage, surestaries, droits et taxes…" autoComplete="off" />
            <ServiceCatalogDatalist items={catalog.items} />
          </label>
        )}
        <label className="flex flex-col gap-1 text-[11px] uppercase tracking-wider text-ink-3">
          Fournisseur
          <select required value={form.supplier_id} onChange={(e) => setForm({ ...form, supplier_id: e.target.value })} className={inputClass}>
            <option value="">— Choisir —</option>
            {(suppliers ?? []).map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
          </select>
        </label>
        <label className="flex flex-col gap-1 text-[11px] uppercase tracking-wider text-ink-3">
          Libellé
          <input required value={form.label} onChange={(e) => setForm({ ...form, label: e.target.value })} className={inputClass} placeholder="Acconage conteneur, transport…" />
        </label>
        <label className="flex flex-col gap-1 text-[11px] uppercase tracking-wider text-ink-3">
          Montant HT {line ? `(${line.currency_code})` : ""}
          <input required type="number" min={1} step="1" value={form.amount} onChange={(e) => setForm({ ...form, amount: e.target.value })} className={`${inputClass} mono text-right`} />
        </label>
        <label className="flex flex-col gap-1 text-[11px] uppercase tracking-wider text-ink-3 md:col-span-2">
          Pièces justificatives (PDF)
          <input ref={filesRef} type="file" accept="application/pdf" multiple className={inputClass} />
        </label>
        <label className="flex flex-col gap-1 text-[11px] uppercase tracking-wider text-ink-3 md:col-span-2">
          Note
          <input value={form.note} onChange={(e) => setForm({ ...form, note: e.target.value })} className={inputClass} placeholder="Précision pour le responsable financier" />
        </label>
      </div>
      {!quoted && (
        <p className="text-[12px] text-ink-3">Dossier repris sans cotation SILARIS : nature au catalogue, montant libre ; les pièces PDF restent obligatoires.</p>
      )}
      {line && line.remaining !== null && Number(form.amount) > line.remaining && (
        <p className="rounded-lg bg-warn-soft px-3 py-2 text-xs text-warn">
          Dépasse le reste disponible sur « {line.description} » ({money(line.remaining, line.currency_code)}). Si ce frais dépasse la cotation, actualisez-la par un avenant.
        </p>
      )}
      {error && <p className="rounded-lg bg-crit-soft px-3 py-2 text-xs text-crit">{error}</p>}
      <div className="flex items-center gap-3">
        <button type="submit" disabled={!ready || save.isPending} className={`${buttonSecondary} !py-2`}>Enregistrer le brouillon</button>
        <button type="button" onClick={() => save.mutate(true)} disabled={!ready || save.isPending} className={`${buttonPrimary} !py-2`}>
          {save.isPending ? "Envoi…" : "Soumettre"}
        </button>
      </div>
    </form>
  );
}
