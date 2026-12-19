"use client";

import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { useEffect, useMemo, useRef, useState } from "react";
import { problemMessage, rawApi } from "@/lib/api";
import { Field, buttonPrimary, buttonSecondary, inputClass } from "@/components/Field";
import { CountrySelect } from "@/components/CountrySelect";
import { useAuth, useCan } from "@/stores/auth";

interface Branch {
  id: string;
  name: string;
  code: string;
  kind: "own" | "partner";
  partner_name: string | null;
  country_code: string | null;
  city: string | null;
  timezone: string;
  address: { line1?: string; postal_code?: string } | null;
  phone: string | null;
  email: string | null;
  is_active: boolean;
}

interface Company {
  id: string;
  legal_name: string;
  code: string;
  tax_id: string | null;
  currency_code: string;
  address: { line1?: string; city?: string; country?: string } | null;
  shipment_settings: { reference_format?: string; reference_prefix?: string; road_reference_code?: string | null } | null;
  logo_document_id: string | null;
  branches: Branch[];
}

const FORMAT_PRESETS = [
  { format: "{DIRECTION}{YEAR}{SEQ:3}", label: "IMP2027001 / EXP2027001 — sens + année, sans séparateur" },
  { format: "{DIRECTION}-{YEAR}-{SEQ:5}", label: "IMP-2026-00128 / EXP-2026-00128 — sens + année" },
  { format: "{COMPANY}-{DIRECTION}-{YEAR}-{SEQ:4}", label: "TAL-IMP-2026-0128 — société + sens + année" },
  { format: "{COMPANY}-{YEAR}-{SEQ:5}", label: "TAL-2026-00128 — code société + année" },
  { format: "{PREFIX}-{YEAR}-{SEQ:4}", label: "SAHA-2026-0128 — préfixe libre + année" },
  { format: "{PREFIX}/{BRANCH}/{YY}/{SEQ:4}", label: "SAHA/ABJ/26/0128 — préfixe + agence" },
  { format: "{PREFIX}{YY}{MONTH}-{SEQ:4}", label: "SAHA2607-0128 — préfixe + année/mois" },
  { format: "{BRANCH}-{YEAR}-{SEQ:5}", label: "ABJ-2026-00128 — code agence + année" },
];

/**
 * Un correspondant peut se trouver n'importe où : la liste complète de l'IANA
 * est exposée, les fuseaux de la zone d'activité historique restant en tête.
 */
const FREQUENT_TIMEZONES = [
  "Africa/Abidjan", "Africa/Dakar", "Africa/Bamako", "Africa/Conakry", "Africa/Ouagadougou",
  "Africa/Lome", "Africa/Cotonou", "Africa/Accra", "Africa/Lagos", "Africa/Douala",
  "Africa/Casablanca", "Africa/Tunis", "Africa/Algiers", "Europe/Paris", "UTC",
];

function allTimezones(): string[] {
  const supported = Intl.supportedValuesOf?.("timeZone") ?? [];
  const rest = supported.filter((tz) => !FREQUENT_TIMEZONES.includes(tz)).sort();

  return [...FREQUENT_TIMEZONES, ...rest];
}

function CompanyTab({ company, canUpdate }: { company: Company; canUpdate: boolean }) {
  const queryClient = useQueryClient();
  const [form, setForm] = useState({
    legal_name: company.legal_name,
    tax_id: company.tax_id ?? "",
    currency_code: company.currency_code,
    line1: company.address?.line1 ?? "",
    city: company.address?.city ?? "",
    country: company.address?.country ?? "",
    reference_format: company.shipment_settings?.reference_format ?? "{COMPANY}-{YEAR}-{SEQ:5}",
    reference_prefix: company.shipment_settings?.reference_prefix ?? company.code,
    road_reference_code: company.shipment_settings?.road_reference_code ?? "",
  });
  const [preview, setPreview] = useState<{ import: string; export: string } | null>(null);
  const [message, setMessage] = useState<string | null>(null);
  const [logoUrl, setLogoUrl] = useState<string | null>(null);
  const fileRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    rawApi.GET(`/v1/admin/companies/${company.id}/logo-url`).then(({ data }) => {
      setLogoUrl((data as { logo_url: string | null } | undefined)?.logo_url ?? null);
    });
  }, [company.id]);

  useEffect(() => {
    const timer = setTimeout(async () => {
      const { data } = await rawApi.GET(`/v1/admin/companies/${company.id}/reference-preview`, {
        params: { query: { format: form.reference_format, prefix: form.reference_prefix } },
      });
      setPreview((data as { previews: { import: string; export: string } } | undefined)?.previews ?? null);
    }, 250);
    return () => clearTimeout(timer);
  }, [company.id, form.reference_format, form.reference_prefix]);

  const save = useMutation({
    mutationFn: async () => {
      const { error: problem } = await rawApi.PATCH(`/v1/admin/companies/${company.id}`, {
        body: {
          legal_name: form.legal_name,
          tax_id: form.tax_id || null,
          currency_code: form.currency_code,
          address: { line1: form.line1, city: form.city, country: form.country },
          shipment_settings: {
            reference_format: form.reference_format,
            reference_prefix: form.reference_prefix,
            road_reference_code: form.road_reference_code || null,
          },
        },
      });
      if (problem) throw problem;
    },
    onSuccess: () => {
      setMessage("Paramètres enregistrés.");
      queryClient.invalidateQueries({ queryKey: ["companies"] });
    },
    onError: (problem) => setMessage(problemMessage(problem)),
  });

  async function uploadLogo(file: File) {
    const base = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8088/api";
    const body = new FormData();
    body.append("logo", file);
    const response = await fetch(`${base}/v1/admin/companies/${company.id}/logo`, {
      method: "POST",
      headers: { Authorization: `Bearer ${useAuth.getState().token ?? ""}` },
      body,
    });
    if (!response.ok) return setMessage("Logo refusé (PNG/JPG/WebP, 2 Mo max).");
    const result = (await response.json()) as { logo_url: string };
    setLogoUrl(result.logo_url);
    setMessage("Logo mis à jour.");
  }

  return (
    <div className="flex flex-col gap-4">
      {message && <p className="rounded-lg bg-ok-soft px-3 py-2 text-xs text-ok">{message}</p>}

      <section className="rounded-xl border border-line bg-surface p-5 shadow-sm">
        <h2 className="pb-4 text-sm font-bold">Informations légales</h2>
        <div className="grid gap-4 md:grid-cols-3">
          <Field label="Raison sociale" className="md:col-span-2">
            <input value={form.legal_name} onChange={(e) => setForm({ ...form, legal_name: e.target.value })} disabled={!canUpdate} className={inputClass} />
          </Field>
          <Field label="Code société">
            <input value={company.code} disabled className={`${inputClass} mono opacity-60`} />
          </Field>
          <Field label="RCCM / Identifiant fiscal" className="md:col-span-2">
            <input value={form.tax_id} onChange={(e) => setForm({ ...form, tax_id: e.target.value })} disabled={!canUpdate} placeholder="CI-ABJ-2020-B-12345" className={`${inputClass} mono`} />
          </Field>
          <Field label="Devise">
            <select value={form.currency_code} onChange={(e) => setForm({ ...form, currency_code: e.target.value })} disabled={!canUpdate} className={inputClass}>
              {["XOF", "EUR", "USD", "GNF", "MAD", "NGN", "GHS", "CNY"].map((code) => <option key={code} value={code}>{code}</option>)}
            </select>
          </Field>
          <Field label="Adresse" className="md:col-span-2">
            <input value={form.line1} onChange={(e) => setForm({ ...form, line1: e.target.value })} disabled={!canUpdate} placeholder="Zone portuaire, Vridi" className={inputClass} />
          </Field>
          <Field label="Ville">
            <input value={form.city} onChange={(e) => setForm({ ...form, city: e.target.value })} disabled={!canUpdate} className={inputClass} />
          </Field>
          <Field label="Pays">
            <CountrySelect value={form.country} onChange={(v) => setForm({ ...form, country: v })} />
          </Field>
        </div>
      </section>

      <section className="rounded-xl border border-line bg-surface p-5 shadow-sm">
        <h2 className="text-sm font-bold">Numérotation des dossiers</h2>
        <p className="pb-4 pt-1 text-xs text-ink-3">
          Placeholders : <span className="mono">{"{PREFIX}"}</span> préfixe · <span className="mono">{"{COMPANY}"}</span> code société ·{" "}
          <span className="mono">{"{BRANCH}"}</span> code agence · <span className="mono">{"{YEAR}"}</span> année ·{" "}
          <span className="mono">{"{YY}"}</span> année courte · <span className="mono">{"{MONTH}"}</span> mois ·{" "}
          <span className="mono">{"{DIRECTION}"}</span> sens (IMP / EXP / TRA) ·{" "}
          <span className="mono">{"{SEQ:4}"}</span> séquence (chiffres).
        </p>
        <div className="grid gap-4 md:grid-cols-3">
          <Field label="Préfixe">
            <input maxLength={16} value={form.reference_prefix} onChange={(e) => setForm({ ...form, reference_prefix: e.target.value.toUpperCase() })} disabled={!canUpdate} className={`${inputClass} mono`} />
          </Field>
          <Field label="Format" className="md:col-span-2">
            <select value={form.reference_format} onChange={(e) => setForm({ ...form, reference_format: e.target.value })} disabled={!canUpdate} className={inputClass}>
              {FORMAT_PRESETS.map((preset) => <option key={preset.format} value={preset.format}>{preset.label}</option>)}
              {!FORMAT_PRESETS.some((p) => p.format === form.reference_format) && (
                <option value={form.reference_format}>{form.reference_format} — personnalisé</option>
              )}
            </select>
          </Field>
          <Field label="Code des dossiers terrestres">
            <input maxLength={4} value={form.road_reference_code} placeholder="TER" disabled={!canUpdate}
              onChange={(e) => setForm({ ...form, road_reference_code: e.target.value.toUpperCase().replace(/[^A-Z]/g, "") })}
              className={`${inputClass} mono`} />
          </Field>
          <p className="self-end pb-2 text-xs text-ink-3 md:col-span-2">
            Facultatif : un dossier routier prend ce code à la place du sens, avec sa propre série (TER2027001).
          </p>
          <div className="md:col-span-3">
            <span className="text-[10px] uppercase tracking-wide text-ink-3">Aperçu du prochain dossier</span>
            <div className="flex flex-wrap gap-x-10 gap-y-2 pt-1">
              {([["import", "Import"], ["export", "Export"]] as const).map(([key, label]) => (
                <div key={key}>
                  <div className="text-[10px] font-semibold uppercase tracking-wide text-ink-3">{label}</div>
                  <div className="mono text-lg font-bold text-sea">{preview?.[key] ?? "…"}</div>
                </div>
              ))}
            </div>
            {preview !== null && preview.import === preview.export && (
              <p className="pt-2 text-xs text-ink-3">
                Ce format ne distingue pas les sens — ajoutez <span className="mono">{"{DIRECTION}"}</span> pour les séparer.
              </p>
            )}
          </div>
        </div>
      </section>

      <section className="rounded-xl border border-line bg-surface p-5 shadow-sm">
        <h2 className="pb-4 text-sm font-bold">Logo</h2>
        <div className="grid gap-4 md:grid-cols-3">
          <div className="md:col-span-3">
            <span className="text-[10px] uppercase tracking-wide text-ink-3">Logo</span>
            <div className="flex items-center gap-4 pt-2">
              {logoUrl ? (
                // eslint-disable-next-line @next/next/no-img-element
                <img src={logoUrl} alt="Logo de la société" className="h-14 rounded-lg border border-line bg-white object-contain p-1" />
              ) : (
                <div className="grid h-14 w-24 place-items-center rounded-lg border border-dashed border-line-strong text-[10px] text-ink-3">Aucun</div>
              )}
              {canUpdate && (
                <>
                  <input ref={fileRef} type="file" accept="image/png,image/jpeg,image/webp" className="hidden"
                    onChange={(e) => { const f = e.target.files?.[0]; if (f) uploadLogo(f); }} />
                  <button type="button" onClick={() => fileRef.current?.click()} className={buttonSecondary}>
                    {logoUrl ? "Remplacer le logo" : "Ajouter un logo"}
                  </button>
                  <span className="text-[11px] text-ink-3">PNG, JPG ou WebP · 2 Mo max</span>
                </>
              )}
            </div>
          </div>
        </div>
      </section>

      {canUpdate && (
        <div>
          <button onClick={() => save.mutate()} disabled={save.isPending} className={buttonPrimary}>
            Enregistrer les paramètres
          </button>
        </div>
      )}
    </div>
  );
}

function BranchesTab({ company, canCreate }: { company: Company; canCreate: boolean }) {
  const queryClient = useQueryClient();
  const emptyBranch = {
    name: "", kind: "own" as "own" | "partner", partner_name: "",
    country_code: "", city: "", line1: "", postal_code: "",
    timezone: "Africa/Abidjan", phone: "", email: "",
  };
  const [form, setForm] = useState(emptyBranch);
  const [showForm, setShowForm] = useState(false);
  const [suggestedCode, setSuggestedCode] = useState("");
  const [error, setError] = useState<string | null>(null);
  const timezones = useMemo(allTimezones, []);

  // Le code suit la nomenclature UN/LOCODE : on le montre avant création pour
  // que l'utilisateur sache sous quel code l'agence apparaîtra.
  useEffect(() => {
    if (form.country_code === "" || form.city.trim() === "") {
      setSuggestedCode("");

      return;
    }
    const timer = setTimeout(async () => {
      const { data } = await rawApi.GET("/v1/admin/branches/code-preview", {
        params: { query: { country_code: form.country_code, city: form.city.trim() } },
      });
      setSuggestedCode((data as { code?: string } | undefined)?.code ?? "");
    }, 300);

    return () => clearTimeout(timer);
  }, [form.country_code, form.city]);

  const create = useMutation({
    mutationFn: async () => {
      const { line1, postal_code, ...rest } = form;
      const { error: problem } = await rawApi.POST(`/v1/admin/companies/${company.id}/branches`, {
        body: {
          ...rest,
          partner_name: form.kind === "partner" ? form.partner_name : null,
          address: line1 || postal_code ? { line1, postal_code } : {},
          phone: form.phone || null,
          email: form.email || null,
        },
      });
      if (problem) throw problem;
    },
    onSuccess: () => {
      setShowForm(false);
      setForm(emptyBranch);
      setError(null);
      queryClient.invalidateQueries({ queryKey: ["companies"] });
    },
    onError: (problem) => setError(problemMessage(problem)),
  });

  const toggle = useMutation({
    mutationFn: async (branch: Branch) => {
      const { error: problem } = await rawApi.PATCH(`/v1/admin/branches/${branch.id}`, { body: { is_active: !branch.is_active } });
      if (problem) throw problem;
    },
    onSuccess: () => queryClient.invalidateQueries({ queryKey: ["companies"] }),
  });

  return (
    <div className="flex flex-col gap-4">
      <div className="flex items-start">
        <p className="text-[13px] text-ink-3">
          Agences de {company.legal_name} — implantations propres et correspondants partenaires. Le code agence sert dans les références dossier.
        </p>
        {canCreate && (
          <button onClick={() => setShowForm((v) => !v)} className={`ml-auto ${buttonPrimary}`}>+ Nouvelle agence</button>
        )}
      </div>

      {showForm && (
        <form onSubmit={(e) => { e.preventDefault(); create.mutate(); }} className="grid gap-4 rounded-xl border border-line bg-surface p-5 shadow-sm md:grid-cols-3">
          <Field label="Type d'implantation" className="md:col-span-3">
            <div className="flex gap-2">
              {([["own", "Agence propre"], ["partner", "Correspondant partenaire"]] as const).map(([key, label]) => (
                <button
                  key={key}
                  type="button"
                  onClick={() => setForm({ ...form, kind: key })}
                  className={`rounded-full border px-3.5 py-1 text-xs font-semibold ${
                    form.kind === key ? "border-ink bg-ink text-paper" : "border-line-strong text-ink-2 hover:bg-paper"
                  }`}
                >
                  {label}
                </button>
              ))}
            </div>
          </Field>

          <Field label="Nom de l'agence" className={form.kind === "partner" ? "" : "md:col-span-2"}>
            <input required value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} placeholder="Agence Abidjan" className={inputClass} />
          </Field>
          {form.kind === "partner" && (
            <Field label="Raison sociale du correspondant">
              <input required value={form.partner_name} onChange={(e) => setForm({ ...form, partner_name: e.target.value })} placeholder="Global Freight Ltd" className={inputClass} />
            </Field>
          )}
          <Field label="Code agence">
            <input
              readOnly
              value={suggestedCode}
              placeholder="généré"
              className={`${inputClass} mono bg-paper text-ink-2`}
            />
          </Field>

          <Field label="Pays">
            <CountrySelect required value={form.country_code} onChange={(code2) => setForm({ ...form, country_code: code2 })} />
          </Field>
          <Field label="Ville">
            <input required value={form.city} onChange={(e) => setForm({ ...form, city: e.target.value })} placeholder="Abidjan" className={inputClass} />
          </Field>
          <Field label="Fuseau horaire">
            <select value={form.timezone} onChange={(e) => setForm({ ...form, timezone: e.target.value })} className={inputClass}>
              {timezones.map((tz) => <option key={tz} value={tz}>{tz}</option>)}
            </select>
          </Field>

          <Field label="Adresse" className="md:col-span-2">
            <input value={form.line1} onChange={(e) => setForm({ ...form, line1: e.target.value })} placeholder="Zone portuaire, rue du Havre" className={inputClass} />
          </Field>
          <Field label="Code postal">
            <input value={form.postal_code} onChange={(e) => setForm({ ...form, postal_code: e.target.value })} className={`${inputClass} mono`} />
          </Field>

          <Field label="Téléphone">
            <input value={form.phone} onChange={(e) => setForm({ ...form, phone: e.target.value })} className={`${inputClass} mono`} />
          </Field>
          <Field label="Email" className="md:col-span-2">
            <input type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} className={inputClass} />
          </Field>

          {error && <p className="rounded-lg bg-crit-soft px-3 py-2 text-xs text-crit md:col-span-3">{error}</p>}
          <div className="flex gap-2 md:col-span-3">
            <button type="submit" disabled={create.isPending} className={buttonPrimary}>Créer l&apos;agence</button>
            <button type="button" onClick={() => setShowForm(false)} className={buttonSecondary}>Annuler</button>
          </div>
        </form>
      )}

      <div className="overflow-x-auto rounded-xl border border-line bg-surface shadow-sm">
        <table className="w-full text-[13px]">
          <thead>
            <tr className="border-b border-line text-left text-[10px] uppercase tracking-wider text-ink-3">
              <th className="px-3 py-2.5">Code</th>
              <th className="px-3 py-2.5">Nom</th>
              <th className="px-3 py-2.5">Type</th>
              <th className="px-3 py-2.5">Localisation</th>
              <th className="px-3 py-2.5">Fuseau</th>
              <th className="px-3 py-2.5">Contact</th>
              <th className="px-3 py-2.5">Statut</th>
              <th className="px-3 py-2.5" />
            </tr>
          </thead>
          <tbody>
            {company.branches.map((branch) => (
              <tr key={branch.id} className="border-b border-line last:border-0">
                <td className="mono px-3 py-2.5 font-semibold text-sea">{branch.code}</td>
                <td className="px-3 py-2.5">
                  {branch.name}
                  {branch.partner_name && <span className="block text-[11px] text-ink-3">{branch.partner_name}</span>}
                </td>
                <td className="px-3 py-2.5">
                  <span className={`rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${branch.kind === "partner" ? "bg-sea-soft text-sea" : "bg-paper text-ink-2"}`}>
                    {branch.kind === "partner" ? "Partenaire" : "Propre"}
                  </span>
                </td>
                <td className="px-3 py-2.5 text-ink-2">
                  {branch.city ? `${branch.city}${branch.country_code ? ` (${branch.country_code})` : ""}` : "—"}
                </td>
                <td className="px-3 py-2.5 text-ink-2">{branch.timezone}</td>
                <td className="px-3 py-2.5 text-ink-2">
                  {branch.phone && <span className="mono block">{branch.phone}</span>}
                  {branch.email ?? (branch.phone ? "" : "—")}
                </td>
                <td className="px-3 py-2.5">
                  <span className={`rounded-full px-2.5 py-0.5 text-[11px] font-semibold ${branch.is_active ? "bg-ok-soft text-ok" : "bg-warn-soft text-warn"}`}>
                    {branch.is_active ? "Active" : "Inactive"}
                  </span>
                </td>
                <td className="px-3 py-2.5">
                  {canCreate && (
                    <button onClick={() => toggle.mutate(branch)} className="text-xs font-semibold text-sea hover:underline">
                      {branch.is_active ? "Désactiver" : "Activer"}
                    </button>
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}

interface OdooConnection {
  base_url: string;
  database: string;
  username: string;
  health_status: "unknown" | "healthy" | "degraded" | "down";
  last_healthcheck_at: string | null;
}

interface OdooStatus {
  connection: OdooConnection | null;
  partners_from_odoo: boolean;
  shipments_to_odoo: boolean;
  purchases_to_odoo: boolean;
  webhook_configured: boolean;
}

const odooHealth = { unknown: "Jamais vérifiée", healthy: "Connectée", degraded: "Dégradée", down: "Injoignable" };

function OdooTab({ canConfigure }: { canConfigure: boolean }) {
  const { data } = useQuery({
    queryKey: ["odoo-status"],
    queryFn: async () => (await rawApi.GET("/v1/odoo/status")).data as OdooStatus,
  });
  if (data === undefined) return <p className="py-8 text-center text-ink-3">Chargement…</p>;
  const connection = data.connection;

  return (
    <section className="rounded-xl border border-line bg-surface p-5 shadow-sm">
      <div className="flex items-center gap-3 pb-1">
        <h2 className="text-sm font-bold">Liaison Odoo</h2>
        {connection && (
          <span className="ml-auto text-[12px] text-ink-2">
            {odooHealth[connection.health_status]}
            {connection.last_healthcheck_at && ` · vérifiée le ${new Date(connection.last_healthcheck_at).toLocaleString("fr-FR")}`}
          </span>
        )}
      </div>
      <p className="pb-4 text-xs text-ink-3">
        SILARIS échange avec votre base Odoo au nom d&apos;un utilisateur Odoo dédié, avec sa clé API. Odoo en ligne limite
        une clé à trois mois ; sur Odoo.sh, sa durée se choisit à la création. Créez la suivante avant l&apos;échéance et
        saisissez-la ici.
      </p>
      {/* La clé n'est jamais renvoyée par l'API : le formulaire repart de la connexion enregistrée. */}
      <OdooForm key={connection?.base_url ?? "new"} initial={connection} canConfigure={canConfigure} />
      {connection && <OdooLinks status={data} canConfigure={canConfigure} />}
      {connection && <OdooReprise canConfigure={canConfigure} />}
      {canConfigure && <TenantPurge />}
    </section>
  );
}

function OdooForm({ initial, canConfigure }: { initial: OdooConnection | null; canConfigure: boolean }) {
  const queryClient = useQueryClient();
  const [form, setForm] = useState({
    base_url: initial?.base_url ?? "", database: initial?.database ?? "", username: initial?.username ?? "", api_key: "",
  });
  const [message, setMessage] = useState<string | null>(null);

  const save = useMutation({
    mutationFn: async () => {
      const { data, error } = await rawApi.PUT("/v1/odoo/config", { body: form });
      if (error) throw new Error(problemMessage(error));
      return data as { healthy: boolean };
    },
    onSuccess: ({ healthy }) => {
      setForm((f) => ({ ...f, api_key: "" }));
      setMessage(healthy ? "Connexion établie." : "Enregistrée, mais Odoo refuse la connexion : vérifiez l'adresse, la base et la clé.");
      queryClient.invalidateQueries({ queryKey: ["odoo-status"] });
    },
    onError: (e) => setMessage(e.message),
  });

  return (
    <form className="flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); save.mutate(); }}>
      <div className="grid grid-cols-2 gap-4">
        <Field label="Adresse">
          <input required value={form.base_url} disabled={!canConfigure} placeholder="https://nom.odoo.com"
            onChange={(e) => setForm({ ...form, base_url: e.target.value })} className={`${inputClass} mono`} />
        </Field>
        <Field label="Base de données">
          <input required maxLength={128} value={form.database} disabled={!canConfigure}
            onChange={(e) => setForm({ ...form, database: e.target.value })} className={`${inputClass} mono`} />
        </Field>
        <Field label="Utilisateur Odoo">
          <input required maxLength={128} value={form.username} disabled={!canConfigure} placeholder="silaris-sync"
            onChange={(e) => setForm({ ...form, username: e.target.value })} className={inputClass} />
        </Field>
        <Field label="Clé API">
          <input required type="password" autoComplete="off" maxLength={256} value={form.api_key} disabled={!canConfigure}
            placeholder={initial ? "Ressaisir la clé pour enregistrer" : "Clé créée dans Odoo"}
            onChange={(e) => setForm({ ...form, api_key: e.target.value })} className={`${inputClass} mono`} />
        </Field>
      </div>
      {message && <p className="text-[12px] text-ink-2" role="status">{message}</p>}
      {canConfigure && (
        <div>
          <button type="submit" disabled={save.isPending} className={buttonPrimary}>
            {save.isPending ? "Vérification…" : "Enregistrer et tester"}
          </button>
        </div>
      )}
    </form>
  );
}

/** Étape 29 — tiers tenus dans Odoo (D2, webhook), dossiers envoyés dans Odoo (D1) et demandes d'achat validées dans Odoo (D4, D14). */
function OdooLinks({ status, canConfigure }: { status: OdooStatus; canConfigure: boolean }) {
  const queryClient = useQueryClient();
  const [webhookUrl, setWebhookUrl] = useState<string | null>(null);
  const [message, setMessage] = useState<string | null>(null);

  const toggle = useMutation({
    mutationFn: async ({ path, enabled }: { path: "/v1/odoo/partners" | "/v1/odoo/shipments" | "/v1/odoo/purchases"; enabled: boolean }) => {
      const { error } = await rawApi.PUT(path, { body: { enabled } });
      if (error) throw new Error(problemMessage(error));
    },
    onSuccess: () => {
      setMessage(null);
      queryClient.invalidateQueries({ queryKey: ["odoo-status"] });
      queryClient.invalidateQueries({ queryKey: ["auth", "me"] });
    },
    onError: (e) => setMessage(e.message),
  });

  const rotate = useMutation({
    mutationFn: async () => {
      const { data, error } = await rawApi.POST("/v1/odoo/webhook-token");
      if (error) throw new Error(problemMessage(error));
      return (data as { webhook_url: string }).webhook_url;
    },
    onSuccess: (url) => {
      setWebhookUrl(url);
      queryClient.invalidateQueries({ queryKey: ["odoo-status"] });
    },
    onError: (e) => setMessage(e.message),
  });

  return (
    <div className="mt-6 flex flex-col gap-3 border-t border-line pt-5">
      <h3 className="text-sm font-bold">Tiers tenus dans Odoo</h3>
      <p className="text-xs text-ink-3">
        Activé, les clients, prospects et fournisseurs se créent dans Odoo et descendent dans SILARIS, qui ferme leur création
        et la modification du code, du nom, du NCC et du rôle. À activer une fois les tiers existants repris.
      </p>
      <label className="flex items-center gap-2 text-[13px]">
        <input type="checkbox" checked={status.partners_from_odoo} disabled={!canConfigure || toggle.isPending}
          onChange={(e) => toggle.mutate({ path: "/v1/odoo/partners", enabled: e.target.checked })} />
        Les fiches tiers viennent d&apos;Odoo
      </label>
      <p className="text-xs text-ink-3">
        Adresse du webhook, à poser dans l&apos;automatisation Odoo sur les contacts (création et modification) :{" "}
        {status.webhook_configured ? "une adresse est en service." : "aucune adresse créée."} Sans webhook, les fiches arrivent
        au plus tard dans l&apos;heure.
      </p>
      {webhookUrl && (
        <div className="flex flex-col gap-1">
          <input readOnly value={webhookUrl} onFocus={(e) => e.currentTarget.select()} className={`${inputClass} mono`}
            aria-label="Adresse du webhook" />
          <p className="text-[12px] text-ink-2" role="status">
            Copiez-la maintenant dans Odoo : elle ne sera plus affichée, et l&apos;ancienne adresse ne fonctionne plus.
          </p>
        </div>
      )}
      {canConfigure && (
        <div>
          <button type="button" onClick={() => rotate.mutate()} disabled={rotate.isPending} className={buttonSecondary}>
            {status.webhook_configured ? "Remplacer l'adresse du webhook" : "Créer l'adresse du webhook"}
          </button>
        </div>
      )}
      <h3 className="pt-3 text-sm font-bold">Dossiers envoyés dans Odoo</h3>
      <p className="text-xs text-ink-3">
        Activé, chaque dossier ouvert ensuite devient son compte analytique Odoo (numéro, client, plan, type, BL, navire,
        étape, conteneurs) et le suit à chaque étape. Avant toute ouverture, Odoo contrôle le crédit du client : s&apos;il
        refuse, le dossier n&apos;est pas ouvert et son message s&apos;affiche. Les dossiers déjà ouverts sont repris à part.
      </p>
      <label className="flex items-center gap-2 text-[13px]">
        <input type="checkbox" checked={status.shipments_to_odoo} disabled={!canConfigure || toggle.isPending}
          onChange={(e) => toggle.mutate({ path: "/v1/odoo/shipments", enabled: e.target.checked })} />
        Les dossiers partent dans Odoo
      </label>
      <h3 className="pt-3 text-sm font-bold">Demandes d&apos;achat validées dans Odoo</h3>
      <p className="text-xs text-ink-3">
        Activé, chaque demande d&apos;achat soumise devient une demande de prix Odoo au nom du fournisseur (ligne « Débours
        dossier », analytique du dossier, pièces PDF jointes), que la direction financière et la gérante approuvent dans Odoo.
        L&apos;état redescend sur la demande (en approbation, validée avec le n° de bon de commande, refusée avec le motif) et
        l&apos;agent est prévenu par e-mail. Posez aussi le webhook sur les bons de commande (changement d&apos;état) ; sans
        lui, l&apos;état arrive au plus tard dans l&apos;heure.
      </p>
      <label className="flex items-center gap-2 text-[13px]">
        <input type="checkbox" checked={status.purchases_to_odoo} disabled={!canConfigure || toggle.isPending}
          onChange={(e) => toggle.mutate({ path: "/v1/odoo/purchases", enabled: e.target.checked })} />
        Les demandes d&apos;achat partent dans Odoo
      </label>
      {message && <p className="text-[12px] text-ink-2" role="status">{message}</p>}
    </div>
  );
}

interface Reprise {
  status: "running" | "done" | "failed";
  apply: boolean;
  output?: string;
  finished_at?: string;
}

/** Étape 29, lot 4 — reprise une fois des tiers puis des dossiers Odoo (D7), simulée puis écrite, sans accès au serveur. */
function OdooReprise({ canConfigure }: { canConfigure: boolean }) {
  const queryClient = useQueryClient();
  const [agent, setAgent] = useState("");
  const [branch, setBranch] = useState("");
  const [message, setMessage] = useState<string | null>(null);

  const { data: reprise } = useQuery({
    queryKey: ["odoo-reprise"],
    queryFn: async () => ((await rawApi.GET("/v1/odoo/reprise")).data as { reprise: Reprise | null }).reprise,
    // Elle tourne dans le worker : l'écran suit son rapport jusqu'à la fin.
    refetchInterval: (query) => (query.state.data?.status === "running" ? 2000 : false),
  });

  const start = useMutation({
    mutationFn: async (apply: boolean) => {
      const { data, error } = await rawApi.POST("/v1/odoo/reprise", {
        body: { apply, agent_email: agent || null, branch_code: branch || null },
      });
      if (error) throw new Error(problemMessage(error));
      return (data as { reprise: Reprise | null }).reprise;
    },
    onSuccess: (r) => {
      setMessage(null);
      queryClient.setQueryData(["odoo-reprise"], r);
    },
    onError: (e) => setMessage(e.message),
  });

  const running = reprise?.status === "running" || start.isPending;
  const label = reprise?.apply ? "Reprise" : "Simulation";

  return (
    <div className="mt-6 flex flex-col gap-3 border-t border-line pt-5">
      <h3 className="text-sm font-bold">Reprise des tiers et dossiers Odoo</h3>
      <p className="text-xs text-ink-3">
        À faire une fois, avant d&apos;activer les options ci-dessus : SILARIS reprend les clients et fournisseurs d&apos;Odoo, puis
        ses dossiers. La simulation n&apos;écrit rien ; la reprise n&apos;écrit que dans SILARIS, jamais dans Odoo, et se relance
        sans doublon. L&apos;agent par défaut reçoit les dossiers dont le créateur Odoo n&apos;a pas de compte SILARIS.
      </p>
      <div className="grid grid-cols-2 gap-4">
        <Field label="Agent par défaut (e-mail)">
          <input type="email" value={agent} disabled={!canConfigure} placeholder="Vous, si laissé vide"
            onChange={(e) => setAgent(e.target.value)} className={inputClass} />
        </Field>
        <Field label="Code de l'agence">
          <input maxLength={32} value={branch} disabled={!canConfigure} placeholder="Si plusieurs agences"
            onChange={(e) => setBranch(e.target.value)} className={`${inputClass} mono`} />
        </Field>
      </div>
      {canConfigure && (
        <div className="flex gap-2">
          <button type="button" onClick={() => start.mutate(false)} disabled={running} className={buttonSecondary}>
            Simuler
          </button>
          <button type="button" disabled={running} className={buttonPrimary}
            onClick={() => window.confirm("Écrire la reprise dans SILARIS ? Rien n'est écrit dans Odoo.") && start.mutate(true)}>
            Lancer la reprise
          </button>
        </div>
      )}
      {message && <p className="text-[12px] text-ink-2" role="status">{message}</p>}
      {reprise && (
        <div className="flex flex-col gap-1">
          <p className="text-[12px] text-ink-2" role="status">
            {reprise.status === "running"
              ? `${label} en cours…`
              : `${label} ${reprise.status === "done" ? "terminée" : "en échec"}${reprise.finished_at ? ` le ${new Date(reprise.finished_at).toLocaleString("fr-FR")}` : ""}`}
          </p>
          {reprise.output && (
            <pre className="mono max-h-[28rem] overflow-auto whitespace-pre-wrap rounded-lg border border-line bg-paper p-3 text-[11px] leading-relaxed">
              {reprise.output}
            </pre>
          )}
        </div>
      )}
    </div>
  );
}

export default function SettingsPage() {
  const canUpdate = useCan("companies.update");
  const canCreateBranch = useCan("branches.create");
  const canReadOdoo = useCan("odoo.read");
  const canConfigureOdoo = useCan("odoo.configure");
  const [tab, setTab] = useState<"company" | "branches" | "odoo">("company");

  const { data: companies } = useQuery({
    queryKey: ["companies"],
    queryFn: async () => {
      const { data } = await rawApi.GET("/v1/admin/companies");
      return data as Company[];
    },
  });

  const company = companies?.[0];
  if (!company) return <p className="py-8 text-center text-ink-3">Chargement…</p>;

  return (
    <div className="flex max-w-4xl flex-col gap-4">
      <div>
        <h1 className="text-xl font-bold">Paramètres</h1>
        <p className="text-[13px] text-ink-3">Société, numérotation, agences et identité visuelle</p>
      </div>

      <div className="flex gap-2">
        {([["company", "Société"], ["branches", "Agences"], ...(canReadOdoo ? [["odoo", "Odoo"]] as const : [])] as const).map(([key, label]) => (
          <button
            key={key}
            onClick={() => setTab(key)}
            className={`rounded-full border px-3.5 py-1 text-xs font-semibold ${
              tab === key ? "border-ink bg-ink text-paper" : "border-line-strong text-ink-2 hover:bg-surface"
            }`}
          >
            {label}
          </button>
        ))}
      </div>

      {tab === "company" && <CompanyTab company={company} canUpdate={canUpdate} />}
      {tab === "branches" && <BranchesTab company={company} canCreate={canCreateBranch} />}
      {tab === "odoo" && <OdooTab canConfigure={canConfigureOdoo} />}
    </div>
  );
}

/** Étape 29, lot 4 — remise à blanc avant la reprise : efface les données saisies, garde utilisateurs, paramètres et liaison Odoo. */
function TenantPurge() {
  const queryClient = useQueryClient();
  const [confirm, setConfirm] = useState("");
  const [message, setMessage] = useState<string | null>(null);

  const { data } = useQuery({
    queryKey: ["tenant-purge"],
    queryFn: async () => (await rawApi.GET("/v1/odoo/purge")).data as { purge: Reprise | null; slug: string },
    refetchInterval: (query) => (query.state.data?.purge?.status === "running" ? 2000 : false),
  });
  const purge = data?.purge ?? null;

  const start = useMutation({
    mutationFn: async (apply: boolean) => {
      const { data: r, error } = await rawApi.POST("/v1/odoo/purge", { body: { apply, confirm: apply ? data?.slug ?? confirm : null } });
      if (error) throw new Error(problemMessage(error));
      return (r as { purge: Reprise | null }).purge;
    },
    onSuccess: (p) => {
      setMessage(null);
      setConfirm("");
      queryClient.setQueryData(["tenant-purge"], { purge: p, slug: data?.slug ?? "" });
      void queryClient.invalidateQueries();
    },
    onError: (e) => setMessage(e.message),
  });

  const running = purge?.status === "running" || start.isPending;
  const label = purge?.apply ? "Remise à blanc" : "Simulation";
  // La casse ne compte pas : le libellé du champ s'affiche en capitales, le slug est en minuscules.
  const armed = data?.slug !== undefined && confirm.trim().toLowerCase() === data.slug.toLowerCase();

  return (
    <div className="mt-6 flex flex-col gap-3 border-t border-line pt-5">
      <h3 className="text-sm font-bold">Remise à blanc avant la reprise</h3>
      <p className="text-xs text-ink-3">
        Efface tout ce qui a été saisi dans SILARIS : dossiers et leurs pièces, cotations, demandes d&apos;achat, tiers, documents,
        journaux. Restent les utilisateurs, rôles, sociétés, agences, paramètres, la liaison Odoo et les grilles tarifaires
        générales. <strong className="text-crit">Irréversible.</strong> Simulez d&apos;abord : le rapport compte ce qui partirait.
      </p>
      <div className="flex flex-wrap items-end gap-3">
        <button type="button" onClick={() => start.mutate(false)} disabled={running} className={buttonSecondary}>
          Simuler
        </button>
        <Field label="Identifiant du tenant, pour confirmer">
          <input value={confirm} onChange={(e) => setConfirm(e.target.value)} disabled={running} placeholder={data?.slug ?? "…"} className={`${inputClass} mono`} autoComplete="off" />
        </Field>
        <button type="button" disabled={running || !armed} className={`${buttonPrimary} !bg-crit`}
          onClick={() => window.confirm("Effacer définitivement toutes les données saisies de ce tenant ? Les utilisateurs et la liaison Odoo sont conservés.") && start.mutate(true)}>
          Purger les données
        </button>
      </div>
      {message && <p className="text-[12px] text-crit" role="status">{message}</p>}
      {purge && (
        <div className="flex flex-col gap-1">
          <p className="text-[12px] text-ink-2" role="status">
            {purge.status === "running"
              ? `${label} en cours…`
              : `${label} ${purge.status === "done" ? "terminée" : "en échec"}${purge.finished_at ? ` le ${new Date(purge.finished_at).toLocaleString("fr-FR")}` : ""}`}
          </p>
          {purge.output && (
            <pre className="mono max-h-[28rem] overflow-auto whitespace-pre-wrap rounded-lg border border-line bg-paper p-3 text-[11px] leading-relaxed">
              {purge.output}
            </pre>
          )}
        </div>
      )}
    </div>
  );
}
