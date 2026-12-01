const API_URL = process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000/api";

export class ApiError extends Error {
  status: number;
  errors?: Record<string, string[]>;

  constructor(status: number, message: string, errors?: Record<string, string[]>) {
    super(message);
    this.name = "ApiError";
    this.status = status;
    this.errors = errors;
  }
}

type ApiOptions = RequestInit & { token?: string | null };

// Cache mémoire des lectures (GET) : une même requête refaite dans les secondes qui suivent (retour sur
// une page, deux composants qui demandent la même chose) est servie sans repasser par le réseau.
// Toute écriture (POST/PUT/DELETE réussi) vide le cache, donc l'utilisateur voit toujours ses changements.
const DUREE_CACHE_MS = 20_000;
const SANS_CACHE = /^\/(notifications|logout)/;
const cacheLectures = new Map<string, { a: number; p: Promise<unknown> }>();

export function viderCacheApi(): void {
  cacheLectures.clear();
}

async function requete<T>(path: string, options: ApiOptions): Promise<T> {
  const { token, headers, ...init } = options;
  const res = await fetch(`${API_URL}${path}`, {
    ...init,
    headers: {
      ...(init.body instanceof FormData ? {} : { "Content-Type": "application/json" }),
      Accept: "application/json",
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
      ...headers,
    },
  });

  if (!res.ok) {
    let corps: { message?: string; errors?: Record<string, string[]> } | null = null;
    try {
      corps = await res.json();
    } catch {
      // réponse sans corps JSON 
    }
    throw new ApiError(res.status, corps?.message ?? `Erreur API ${res.status}`, corps?.errors);
  }

  return res.json();
}

export async function api<T>(path: string, options: ApiOptions = {}): Promise<T> {
  const methode = (options.method ?? "GET").toUpperCase();

  if (methode !== "GET") {
    const resultat = await requete<T>(path, options);
    viderCacheApi();
    return resultat;
  }
  if (SANS_CACHE.test(path)) return requete<T>(path, options);

  const cle = `${options.token ?? ""}|${path}`;
  const entree = cacheLectures.get(cle);
  if (entree && Date.now() - entree.a < DUREE_CACHE_MS) {
    return entree.p.then((d) => structuredClone(d) as T);
  }

  const p = requete<T>(path, options);
  cacheLectures.set(cle, { a: Date.now(), p });
  p.catch(() => {
    if (cacheLectures.get(cle)?.p === p) cacheLectures.delete(cle);
  });
  return p.then((d) => structuredClone(d) as T);
}

export function messageErreur(err: unknown): string {
  if (err instanceof ApiError) {
    if (err.status === 429) return "Trop de tentatives. Patientez une minute, puis réessayez.";
    if (err.status >= 500) return "Le serveur a rencontré un problème. Réessayez dans un instant.";
    return err.message;
  }
  return "Impossible de joindre le serveur. Vérifiez votre connexion, puis réessayez.";
}

export async function telechargerFichier(cheminLien: string, token: string): Promise<void> {
  const { url } = await api<{ url: string }>(cheminLien, { token });
  const lien = document.createElement("a");
  lien.href = url;
  lien.rel = "noopener";
  document.body.appendChild(lien);
  lien.click();
  lien.remove();
}

export function urlStockage(chemin: string): string {
  if (/^https?:\/\//.test(chemin)) return chemin;
  return `${API_URL.replace(/\/api\/?$/, "")}/storage/${chemin.replace(/^\/+/, "")}`;
}
