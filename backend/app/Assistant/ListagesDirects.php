<?php

namespace App\Assistant;

use App\Models\Departement;
use App\Models\Role;
use App\Models\Utilisateur;
use Illuminate\Support\Str;

/**
 * Chemin rapide pour les demandes de liste (« Liste tous les utilisateurs », « Montre les événements »…).
 *
 * Ces demandes n'ont pas besoin du modèle : on reconnaît l'intention, on appelle directement l'outil de lecture
 * (mêmes droits, mêmes filtres, même journal) et on met en forme le résultat. Réponse en moins d'une seconde,
 * et aucune donnée inventée puisque le modèle n'intervient pas.
 */
class ListagesDirects
{
    /** Verbes qui indiquent une action et non une simple consultation : on laisse alors le modèle décider. */
    private const VERBES_ACTION = '/\b(cree|creer|ajoute|ajouter|modifie|modifier|change|changer|archive|archiver|publie|publier|supp?rime|supp?rimer|desactive|desactiver|reactive|reactiver|reinitialise|renomme|clotur)/';

    private const DEBUT_LISTE = '/\b(liste|lister|listez|affiche|afficher|montre|montrer|donne|donnez|voir|voudrais voir|quels sont|quelles sont|quel est la liste|combien)\b/';

    /**
     * @return list<array{outil: string, params: array}>|null null si ce n'est pas une demande de liste
     */
    public static function detecter(Utilisateur $u, string $texte): ?array
    {
        $t = ' '.trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($texte)))).' ';

        if (preg_match(self::VERBES_ACTION, $t) || ! preg_match(self::DEBUT_LISTE, $t)) {
            return null;
        }
        if (preg_match('/\b(comment|pourquoi|c est quoi|explique|a quoi sert)\b/', $t)) {
            return null; // question d'explication : mode aide
        }

        if (preg_match('/\b(utilisateur|utilisateurs|compte|comptes|employe|employes|personnel|membre|membres|collaborateur|collaborateurs)\b/', $t)) {
            $params = [];
            foreach (Departement::where('entreprise_id', $u->entreprise_id)->pluck('nom_departement') as $nom) {
                $n = trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($nom))));
                if (strlen($n) >= 3 && str_contains($t, ' '.$n.' ')) {
                    $params['departement'] = $nom;
                }
            }
            foreach (Role::where('entreprise_id', $u->entreprise_id)->pluck('nom_role') as $nom) {
                $n = trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($nom))));
                if (strlen($n) >= 2 && str_contains($t, ' '.$n.' ')) {
                    $params['role'] = $nom;
                }
            }
            if (preg_match('/\b(inactif|inactifs|desactive|desactives|bloque|bloques)\b/', $t)) {
                $params['statut'] = 'inactif';
            } elseif (preg_match('/\b(actif|actifs)\b/', $t)) {
                $params['statut'] = 'actif';
            }

            return [['outil' => 'lister_utilisateurs', 'params' => $params]];
        }

        if (preg_match('/\b(module|modules)\b/', $t)) {
            $params = [];
            if (preg_match('/\b(inactif|inactifs|desactive|desactives|desactivee|desactivees|non actifs?)\b/', $t)) {
                $params['statut'] = 'inactif';
            } elseif (preg_match('/\b(actif|actifs|active|actives|activee|activees|activer)\b/', $t)) {
                $params['statut'] = 'actif';
            }

            return [['outil' => 'lister_modules', 'params' => $params]];
        }
        if (preg_match('/\b(role|roles)\b/', $t)) {
            return [['outil' => 'lister_roles', 'params' => []]];
        }

        if (preg_match('/\b(departement|departements|service|services)\b/', $t)) {
            return [['outil' => 'lister_departements', 'params' => []]];
        }
        if (preg_match('/\b(evenement|evenements|agenda|calendrier)\b/', $t)) {
            return [['outil' => 'lister_evenements', 'params' => []]];
        }
        if (preg_match('/\b(faq|questions frequentes|question)\b/', $t)) {
            return [['outil' => 'lister_faq', 'params' => []]];
        }
        if (preg_match('/\b(formulaire|formulaires)\b/', $t)) {
            return [['outil' => 'lister_formulaires', 'params' => self::statut($t)]];
        }
        if (preg_match('/\b(document|documents|fichier|fichiers)\b/', $t)) {
            return [['outil' => 'lister_documents', 'params' => []]];
        }
        if (preg_match('/\b(page|pages)\b/', $t)) {
            return [['outil' => 'lister_pages', 'params' => self::statut($t)]];
        }

        $types = [];
        if (preg_match('/\b(actualite|actualites)\b/', $t)) {
            $types[] = 'actualite';
        }
        if (preg_match('/\b(annonce|annonces)\b/', $t)) {
            $types[] = 'annonce';
        }
        if (preg_match('/\b(article|articles)\b/', $t)) {
            $types[] = 'article';
        }
        if (preg_match('/\bnotes? de service\b/', $t)) {
            $types[] = 'note_service';
        }
        if (! $types && preg_match('/\b(contenu|contenus|publication|publications)\b/', $t)) {
            $types = ['actualite', 'annonce', 'article', 'note_service'];
        }
        if ($types) {
            $statut = self::statut($t);

            return array_map(fn ($type) => ['outil' => 'lister_contenus', 'params' => ['type' => $type] + $statut], $types);
        }

        return null;
    }

    private static function statut(string $t): array
    {
        if (preg_match('/\b(brouillon|brouillons)\b/', $t)) {
            return ['statut' => 'brouillon'];
        }
        if (preg_match('/\b(archive|archives|archivee|archivees)\b/', $t)) {
            return ['statut' => 'archive'];
        }
        if (preg_match('/\b(cloture|clotures)\b/', $t)) {
            return ['statut' => 'cloture'];
        }

        return [];
    }

    /** Met en forme le résultat d'un outil de lecture : un titre, puis une ligne par élément. */
    public static function formater(string $message, array $donnees): string
    {
        $lignes = [];
        foreach ($donnees as $cle => $valeur) {
            if (! is_array($valeur)) {
                continue;
            }
            foreach ($valeur as $ligne) {
                if (! is_array($ligne)) {
                    continue;
                }
                $morceaux = [];
                foreach ($ligne as $champ => $v) {
                    if ($champ === 'id' || $v === null || $v === '' || is_array($v)) {
                        continue;
                    }
                    $morceaux[] = is_bool($v) ? ($v ? $champ : 'non '.$champ) : (string) $v;
                }
                $lignes[] = '- '.implode(' — ', $morceaux);
            }
        }

        return $lignes ? $message."\n".implode("\n", $lignes) : $message;
    }
}
