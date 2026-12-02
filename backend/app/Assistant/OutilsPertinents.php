<?php

namespace App\Assistant;

use Illuminate\Support\Str;

/**
 * N'envoie au modèle que les outils du domaine dont parle la personne (utilisateurs, contenus, événements…).
 * Le message système + les 30 schémas pèsent environ 6 000 tokens : en garder 4 à 8 divise le temps de réponse
 * (modèle local) et la consommation du quota (API gratuite). Sans mot-clé reconnu, tous les outils sont gardés.
 */
class OutilsPertinents
{
    /** mot cherché dans le message => fragment du nom d'outil */
    private const FAMILLES = [
        'utilisateur|compte|mot de passe|role|employe|personnel|membre|collaborateur' => ['utilisateur', 'mot_de_passe'],
        'departement|service' => ['departement'],
        'actualite|annonce|article|note de service|contenu|publication|publie|archive' => ['contenu'],
        'evenement|agenda|calendrier|reunion' => ['evenement'],
        'faq|question' => ['faq'],
        'page' => ['page'],
        'document|fichier' => ['document'],
        'formulaire' => ['formulaire'],
        'module' => ['modules'],
        'role|permission|droit' => ['roles'],
    ];

    /** Mots qui annoncent une suppression : l'outil de suppression n'est envoyé au modèle que dans ce cas. */
    private const SUPPRESSION = 'supp?r|su+p+rim|efface|enleve|retire|detrui|elimin|delete|vire';

    /** Mots qui annoncent une recherche : l'outil de recherche transversale est alors ajouté. */
    private const RECHERCHE = 'cherche|recherche|trouve|existe|existent|y a|qui est|qui sont|que dit|parle|info|detail|renseign|combien|quel|quelle|qui ';

    /**
     * @param  list<array>  $schemas
     * @return list<array>
     */
    public static function filtrer(array $schemas, string $texte): array
    {
        $t = Str::lower(Str::ascii($texte));
        $fragments = [];
        foreach (self::FAMILLES as $mots => $noms) {
            if (preg_match('/\b('.$mots.')/', $t)) {
                array_push($fragments, ...$noms);
            }
        }
        if (preg_match('/\b('.self::SUPPRESSION.')/', $t)) {
            $fragments[] = 'supprimer';
        }
        if (preg_match('/\b('.self::RECHERCHE.')/', $t) && $fragments) {
            $fragments[] = 'rechercher';
        }
        if (! $fragments) {
            return $schemas;
        }
        // Une demande de suppression sans autre indice : on garde aussi la recherche pour retrouver l'élément.
        if (in_array('supprimer', $fragments, true) && count($fragments) === 1) {
            $fragments[] = 'rechercher';
        }

        $gardes = array_values(array_filter($schemas, function ($s) use ($fragments) {
            $nom = (string) ($s['function']['name'] ?? '');
            foreach ($fragments as $f) {
                if (str_contains($nom, $f)) {
                    return true;
                }
            }

            return false;
        }));

        return $gardes ?: $schemas;
    }
}
