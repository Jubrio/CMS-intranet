const TOKEN_KEY = "cms_token";

export function lireToken(): string | null {
  try {
    return localStorage.getItem(TOKEN_KEY);
  } catch {
    return null;
  }
}

export function enregistrerToken(token: string): void {
  try {
    localStorage.setItem(TOKEN_KEY, token);
  } catch {
    // stockage indisponible : la session ne survivra pas au rechargement
  }
}

export function effacerToken(): void {
  try {
    localStorage.removeItem(TOKEN_KEY);
    sessionStorage.removeItem(CACHE_KEY);
  } catch {
    // rien à effacer
  }
}

// Dernier profil / apparence / menu connus : permet d'afficher l'espace tout de suite au rechargement,
// pendant que les données fraîches sont redemandées au serveur en arrière-plan.
const CACHE_KEY = "cms_session_cache";

export function lireCacheSession<T>(token: string): T | null {
  try {
    const brut = sessionStorage.getItem(CACHE_KEY);
    if (!brut) return null;
    const { jeton, valeur } = JSON.parse(brut) as { jeton: string; valeur: T };
    return jeton === token ? valeur : null;
  } catch {
    return null;
  }
}

export function ecrireCacheSession<T>(token: string, valeur: T): void {
  try {
    sessionStorage.setItem(CACHE_KEY, JSON.stringify({ jeton: token, valeur }));
  } catch {
    // stockage indisponible : pas de rendu instantané, rien de plus
  }
}
