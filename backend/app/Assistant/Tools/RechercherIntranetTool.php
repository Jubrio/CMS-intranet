<?php

namespace App\Assistant\Tools;

use App\Models\Utilisateur;

/**
 * Recherche transversale : « existe-t-il un utilisateur Jean ? », « que dit l'intranet sur les congés ? ».
 * Elle réutilise les outils de lecture existants, donc exactement les mêmes droits, modules actifs et règles de
 * visibilité (une personne ne voit jamais par ce biais ce qu'elle ne peut pas voir ailleurs).
 */
class RechercherIntranetTool implements ToolInterface
{
    use OutilsContenus;
    use OutilsOrganisation;

    private const PAR_DOMAINE = 5;

    private const DOMAINES = ['utilisateurs', 'departements', 'contenus', 'evenements', 'faq', 'pages', 'documents', 'formulaires'];

    public function name(): string
    {
        return 'rechercher_intranet';
    }

    public function schema(): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $this->name(),
                'description' => 'Cherche un mot ou une expression dans tout l\'intranet (comptes, départements, actualités, annonces, articles, notes de service, pages, événements, FAQ, documents, formulaires) '
                    .'et renvoie les éléments trouvés avec leurs informations et un extrait. À utiliser pour « existe-t-il… », « qui est… », « que dit l\'intranet sur… » ou toute question dont on ne connaît pas le type d\'élément.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'recherche' => ['type' => 'string', 'description' => 'Mot-clé ou nom cherché (un ou deux mots, sans phrase entière)'],
                        'domaine' => ['type' => 'string', 'enum' => self::DOMAINES, 'description' => 'Limiter à un domaine (facultatif)'],
                    ],
                    'required' => ['recherche'],
                ],
            ],
        ];
    }

    public function requiresConfirmation(): bool
    {
        return false;
    }

    public function authorize(Utilisateur $utilisateur): bool
    {
        // Réservé aux rôles qui gèrent quelque chose : un simple employé n'a pas accès à l'assistant.
        $gere = $utilisateur->role->permissions()->pluck('code_permission')
            ->contains(fn (string $c) => str_ends_with($c, '.gerer') || str_ends_with($c, '.publier') || $c === 'utilisateurs.departements');
        if (! $gere) {
            return false;
        }

        foreach ($this->outils() as $outil) {
            if ($outil->authorize($utilisateur)) {
                return true;
            }
        }

        return false;
    }

    public function validate(Utilisateur $utilisateur, array $params): array
    {
        $recherche = trim((string) ($params['recherche'] ?? ''));
        if (mb_strlen($recherche) < 2) {
            throw new ToolException('Indiquez au moins un mot à chercher.');
        }
        $domaine = $params['domaine'] ?? null;
        if ($domaine !== null && $domaine !== '' && ! in_array($domaine, self::DOMAINES, true)) {
            throw new ToolException('Domaine inconnu. Domaines possibles : '.implode(', ', self::DOMAINES).'.');
        }

        return ['recherche' => mb_substr($recherche, 0, 100)] + ($domaine ? ['domaine' => $domaine] : []);
    }

    public function summary(array $params): string
    {
        return 'Rechercher dans l\'intranet.';
    }

    /** @return array<string, ToolInterface> */
    private function outils(): array
    {
        return [
            'utilisateurs' => app(ListerUtilisateursTool::class),
            'departements' => app(ListerDepartementsTool::class),
            'contenus' => app(ListerContenusTool::class),
            'evenements' => app(ListerEvenementsTool::class),
            'faq' => app(ListerFaqTool::class),
            'pages' => app(ListerPagesTool::class),
            'documents' => app(ListerDocumentsTool::class),
            'formulaires' => app(ListerFormulairesTool::class),
        ];
    }

    public function execute(Utilisateur $utilisateur, array $params): array
    {
        $p = $this->validate($utilisateur, $params);
        $outils = $this->outils();
        if (isset($p['domaine'])) {
            $outils = array_intersect_key($outils, [$p['domaine'] => true]);
        }
        $outils = array_filter($outils, fn (ToolInterface $o) => $o->authorize($utilisateur));
        if (! $outils) {
            throw new ToolException('Action non autorisée pour votre rôle.');
        }

        // On cherche d'abord l'expression entière ; sans résultat, chaque mot significatif séparément.
        $termes = [$p['recherche']];
        $mots = array_values(array_filter(preg_split('/\s+/', $p['recherche']), fn ($m) => mb_strlen($m) >= 4));
        if (count($mots) > 1 || (count($mots) === 1 && $mots[0] !== $p['recherche'])) {
            array_push($termes, ...array_slice($mots, 0, 3));
        }

        $trouves = [];
        $terme = $p['recherche'];
        foreach ($termes as $terme) {
            $trouves = $this->chercher($utilisateur, $outils, $terme);
            if ($trouves) {
                break;
            }
        }

        $total = array_sum(array_map(fn ($l) => $l['total'], $trouves));
        $donnees = ['total' => $total, 'terme_utilise' => $terme];
        foreach ($trouves as $domaine => $resultat) {
            $donnees[$domaine] = array_slice($resultat['lignes'], 0, self::PAR_DOMAINE);
        }

        return [
            'message' => $total > 0
                ? "{$total} résultat(s) pour « {$terme} » dans : ".implode(', ', array_keys($trouves)).'.'
                : "Aucun résultat pour « {$p['recherche']} » dans l'intranet.",
            'donnees' => $donnees,
            'secret' => null,
        ];
    }

    /**
     * @param  array<string, ToolInterface>  $outils
     * @return array<string, array{total: int, lignes: list<array>}>
     */
    private function chercher(Utilisateur $u, array $outils, string $terme): array
    {
        $resultats = [];
        foreach ($outils as $domaine => $outil) {
            $appels = $domaine === 'contenus' ? $this->appelsContenus($u, $terme) : [['recherche' => $terme]];
            $total = 0;
            $lignes = [];
            foreach ($appels as $params) {
                try {
                    $retour = $outil->execute($u, $params);
                } catch (ToolException) {
                    continue; // module désactivé ou droit manquant pour ce type : on l'ignore
                }
                $donnees = $retour['donnees'];
                $total += (int) ($donnees['total'] ?? 0);
                foreach ($donnees as $cle => $valeur) {
                    if (is_array($valeur) && array_is_list($valeur)) {
                        foreach ($valeur as $ligne) {
                            $lignes[] = array_filter(
                                (isset($params['type']) ? ['type' => $params['type']] : []) + (array) $ligne,
                                fn ($v) => $v !== null && $v !== ''
                            );
                        }
                    }
                }
            }
            if ($lignes) {
                $resultats[$domaine] = ['total' => max($total, count($lignes)), 'lignes' => $lignes];
            }
        }

        return $resultats;
    }

    /** Une recherche par type de contenu et par statut visible pour cette personne. */
    private function appelsContenus(Utilisateur $u, string $terme): array
    {
        $appels = [];
        foreach (self::TYPES_CONTENU as $type) {
            $appels[] = ['type' => $type, 'recherche' => $terme, 'statut' => 'publie'];
            if ($this->acces()->autorise($u, $type, 'publier')) {
                $appels[] = ['type' => $type, 'recherche' => $terme, 'statut' => 'brouillon'];
                $appels[] = ['type' => $type, 'recherche' => $terme, 'statut' => 'archive'];
            }
        }

        return $appels;
    }
}
