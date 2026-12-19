"use client";

import { useQuery } from "@tanstack/react-query";
import { useDeferredValue, useState } from "react";
import { rawApi } from "@/lib/api";
import { inputClass } from "@/components/Field";

export interface DossierOption {
  id: string;
  reference: string;
  client: { name: string | null } | null;
}

/**
 * Choix d'un dossier à la frappe : recherche côté serveur (référence ou client, la liste
 * complète dépasse une page), suggestions filtrées à chaque touche, choix au clic, à Entrée
 * ou, au blur, par un texte égal à une référence. `onPick` reçoit le dossier choisi ;
 * `onChange` suit le texte, la page y remet son identifiant à vide.
 */
export function DossierPicker({
  value,
  onChange,
  onPick,
  enabled = true,
  required,
  className = "",
}: {
  value: string;
  onChange: (text: string) => void;
  onPick: (dossier: DossierOption) => void;
  enabled?: boolean;
  required?: boolean;
  className?: string;
}) {
  const deferred = useDeferredValue(value.trim());
  const [open, setOpen] = useState(false);
  const [index, setIndex] = useState(0);

  const { data } = useQuery({
    queryKey: ["shipments", "picker", deferred],
    enabled,
    placeholderData: (previous) => previous,
    queryFn: async () => {
      const { data: r } = await rawApi.GET("/v1/shipments", {
        params: { query: { per_page: 100, sort: "-reference", ...(deferred ? { "filter[search]": deferred } : {}) } },
      });
      return (r as { data: DossierOption[] }).data;
    },
  });

  // Les résultats serveur déjà reçus, filtrés tout de suite côté client : la liste suit la frappe sans attendre le réseau.
  const needle = value.trim().toLowerCase();
  const suggestions = (data ?? [])
    .filter((s) => needle === "" || s.reference.toLowerCase().includes(needle) || (s.client?.name ?? "").toLowerCase().includes(needle))
    .slice(0, 10);

  const pick = (dossier: DossierOption) => {
    onChange(dossier.reference);
    onPick(dossier);
    setOpen(false);
  };

  return (
    <div className={`relative ${className}`}>
      <input
        required={required}
        value={value}
        placeholder="Référence ou client…"
        autoComplete="off"
        className={`${inputClass} mono`}
        onChange={(e) => { onChange(e.target.value); setOpen(true); setIndex(0); }}
        onFocus={() => setOpen(true)}
        onBlur={() => {
          setOpen(false);
          const exact = suggestions.find((s) => s.reference.toLowerCase() === needle);
          if (exact) onPick(exact);
        }}
        onKeyDown={(e) => {
          if (!open) return;
          if (e.key === "ArrowDown") { e.preventDefault(); setIndex((i) => Math.min(i + 1, suggestions.length - 1)); }
          if (e.key === "ArrowUp") { e.preventDefault(); setIndex((i) => Math.max(i - 1, 0)); }
          if (e.key === "Enter" && suggestions[index]) { e.preventDefault(); pick(suggestions[index]); }
          if (e.key === "Escape") setOpen(false);
        }}
      />
      {open && suggestions.length > 0 && (
        <ul className="absolute z-20 mt-1 max-h-64 w-full overflow-y-auto rounded-lg border border-line bg-surface py-1 shadow-lg">
          {suggestions.map((s, i) => (
            <li key={s.id}>
              <button
                type="button"
                onMouseDown={(e) => { e.preventDefault(); pick(s); }}
                className={`flex w-full items-baseline gap-2 px-3 py-1.5 text-left text-[13px] ${i === index ? "bg-sea/10" : "hover:bg-paper"}`}
              >
                <span className="mono font-semibold text-sea">{s.reference}</span>
                <span className="truncate text-ink-2">{s.client?.name ?? ""}</span>
              </button>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
