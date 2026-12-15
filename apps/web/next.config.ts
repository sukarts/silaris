import path from "node:path";
import type { NextConfig } from "next";

// Lue au build (ARG Docker) : l'origine de l'API est figée dans la CSP comme dans le bundle.
const apiOrigin = new URL(process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8088/api").origin;
const dev = process.env.NODE_ENV !== "production";

// ponytail: 'unsafe-inline' pour les scripts tant que Next n'émet pas de nonce ; nonce via middleware si besoin.
const csp = [
  "default-src 'self'",
  `script-src 'self' 'unsafe-inline'${dev ? " 'unsafe-eval'" : ""}`,
  "style-src 'self' 'unsafe-inline'",
  `img-src 'self' data: blob: ${apiOrigin} https://*.tile.openstreetmap.org`,
  "font-src 'self' data:",
  `connect-src 'self' ${apiOrigin}${dev ? " ws:" : ""}`,
  "frame-ancestors 'none'",
  "object-src 'none'",
  "base-uri 'self'",
  "form-action 'self'",
].join("; ");

const nextConfig: NextConfig = {
  reactStrictMode: true,
  // Sortie autonome pour l'image Docker de production (server.js + deps minimales).
  output: "standalone",
  // Monorepo : la racine de traçage des fichiers remonte au workspace.
  outputFileTracingRoot: path.join(__dirname, "../../"),
  async headers() {
    return [
      {
        source: "/:path*",
        headers: [
          { key: "Content-Security-Policy", value: csp },
          { key: "X-Frame-Options", value: "DENY" },
          { key: "X-Content-Type-Options", value: "nosniff" },
          { key: "Referrer-Policy", value: "strict-origin-when-cross-origin" },
          // La page Route lit la position GPS du chauffeur.
          { key: "Permissions-Policy", value: "camera=(), microphone=(), geolocation=(self)" },
        ],
      },
    ];
  },
};

export default nextConfig;
