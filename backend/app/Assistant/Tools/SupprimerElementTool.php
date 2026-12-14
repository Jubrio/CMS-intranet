<?php

namespace App\Assistant\Tools;

use App\Models\Contenu;
use App\Models\Departement;
use App\Models\Document;
use App\Models\Evenement;
use App\Models\Formulaire;
use App\Models\Image;
use App\Models\QuestionFaq;
use App\Models\Role;
use App\Models\Utilisateur;
use App\Services\DroitsUtilisateurs;
use App\Services\FichiersProfil;
use App\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * Suppression définitive d'un élément de l'intranet. Un seul outil pour tous les types (le schéma envoyé au modèle
 * reste court). Chaque type applique les mêmes règles que son contrôleur : droits, module actif, auteur, portée Manager,
 * et refus quand la suppression casserait l'historique (compte ayant publié, département non vide, rôle attribué…).
 */
class SupprimerElementTool implements ToolInterface
{
    use OutilsContenus;
    use OutilsModules;
    use OutilsOrganisation;
    use RechercheParTitre;
    use ResoutParNom;

    private const TYPES = [
        'utilisateur', 'departement', 'role',
        'actualite', 'annonce', 'article', 'note_service',
        'page', 'evenement', 'faq', 'document', 'formulaire',
    ];

    private const LIBELLES = [
        'utilisateur' => 'le compte', 'departement' => 'le département', 'role' => 'le rôle',
        'actualite' => "l'actualité", 'annonce' => "l'annonce", 'article' => "l'article", 'note_service' => 'la note de service',
        'page' => 'la page', 'evenement' => "l'événement", 'faq' => 'la question FAQ', 'document' => 'le document', 'formulaire' => 'le formulaire',
    ];

    public function __construct(private DroitsUtilisateurs $droits) {}

    public function name(): string
    {
        return 'supprimer_element';
    }

    public function schema(): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $this->name(),
                'description' => 'Supprime DÉFINITIVEMENT un élément : compte utilisateur, département, rôle, actualité, annonce, article, note de service, page, événement, question FAQ, document ou formulaire. '
                    .'À n\'utiliser que si l\'administrateur demande explicitement de supprimer ; pour retirer sans détruire, utiliser archiver / désactiver. '
                    .'Désigner l\'élément par son titre (ou nom, ou e-mail pour un compte), exactement comme l\'administrateur l\'a écrit.',
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => self::TYPES, 'description' => 'Type d\'élément à supprimer'],
                        'cible' => ['type' => 'string', 'description' => 'Titre, nom ou e-mail de l\'élément (exact ou partiel)'],
                        'id' => ['type' => 'integer', 'description' => 'Identifiant, seulement s\'il est connu (facultatif)'],
                    ],
                    'required' => ['type'],
                ],
            ],
        ];
    }

    public function requiresConfirmation(): bool
    {
        return true;
    }

    public function authorize(Utilisateur $utilisateur): bool
    {
        foreach (self::TYPES as $type) {
            if ($this->peutSupprimer($utilisateur, $type)) {
                return true;
            }
        }

        return false;
    }

    private function peutSupprimer(Utilisateur $u, string $type): bool
    {
        return match ($type) {
            'utilisateur' => $this->aPermission($u, 'utilisateurs.gerer'),
            'departement' => $this->aPermission($u, 'utilisateurs.departements'),
            'role' => $this->aPermission($u, 'roles.gerer'),
            'actualite', 'annonce', 'article', 'note_service' => $this->acces()->autorise($u, $type, 'publier'),
            'page' => $this->droitsModules($u, ['pages'], ['pages.gerer']),
            'evenement' => $this->droitsModules($u, ['calendrier', 'evenements'], ['evenements.gerer']),
            'faq' => $this->droitsModules($u, ['faq'], ['faq.gerer']),
            'document' => $this->droitsModules($u, ['documents'], ['documents.gerer']),
            'formulaire' => $this->droitsModules($u, ['formulaires'], ['formulaires.gerer']),
            default => false,
        };
    }

    public function validate(Utilisateur $utilisateur, array $params): array
    {
        [, $canonique] = $this->analyser($utilisateur, $params);

        return $canonique;
    }

    public function summary(array $params): string
    {
        return 'Supprimer définitivement '.self::LIBELLES[$params['type']].' « '.$params['cible'].' »'
            .($params['precision'] ? ' ('.$params['precision'].')' : '').'. Cette action est irréversible.';
    }

    public function execute(Utilisateur $utilisateur, array $params): array
    {
        [$element, $canonique] = $this->analyser($utilisateur, $params);
        $type = $canonique['type'];
        $id = (int) $element->getKey();

        match ($type) {
            'utilisateur' => $this->supprimerUtilisateur($element),
            'departement', 'role', 'faq', 'formulaire' => $this->supprimerSimple($element, $type),
            'evenement' => $this->supprimerAvecNotification($element, 'evenement'),
            'document' => $this->supprimerDocument($element),
            default => $this->supprimerContenu($element, $type),
        };

        return [
            'message' => ucfirst(self::LIBELLES[$type]).' « '.$canonique['cible'].' » a été supprimé'.($this->feminin($type) ? 'e' : '').'.',
            'donnees' => ['type' => $type, 'id' => $id, 'supprime' => $canonique['cible']],
            'secret' => null,
        ];
    }

    private function feminin(string $type): bool
    {
        return in_array($type, ['actualite', 'annonce', 'note_service', 'page', 'faq'], true);
    }

    /** @return array{0: \Illuminate\Database\Eloquent\Model, 1: array} */
    private function analyser(Utilisateur $u, array $params): array
    {
        $validateur = Validator::make($this->renseignes($params), [
            'type' => ['required', 'in:'.implode(',', self::TYPES)],
            'cible' => ['nullable', 'string', 'max:250'],
            'id' => ['nullable', 'integer', 'min:1'],
        ], ['type.in' => 'Le type doit être : '.implode(', ', self::TYPES).'.']);
        if ($validateur->fails()) {
            throw new ToolException('Données invalides : '.implode(' ', $validateur->errors()->all()));
        }
        $d = $validateur->validated();
        $type = $d['type'];
        $id = isset($d['id']) ? (int) $d['id'] : null;
        $cible = $d['cible'] ?? null;

        if (! $this->peutSupprimer($u, $type)) {
            throw new ToolException('Vous ne pouvez pas supprimer '.self::LIBELLES[$type].' : droit manquant ou module désactivé.');
        }
        if (! $id && trim((string) $cible) === '') {
            throw new ToolException('Indiquez le titre, le nom ou l\'e-mail de l\'élément à supprimer.');
        }

        $element = match ($type) {
            'utilisateur' => $this->cibleUtilisateur($u, $id, $cible),
            'departement' => $this->cibleParNom($u, Departement::class, 'nom_departement', 'Département', $id, $cible),
            'role' => $this->cibleParNom($u, Role::class, 'nom_role', 'Rôle', $id, $cible),
            'actualite', 'annonce', 'article', 'note_service' => $this->cibleContenu($u, $type, $id, $cible),
            'page' => $this->retrouverParTitre(Contenu::where('entreprise_id', $u->entreprise_id)->where('type_contenu', 'page'), $id, $cible, 'titre', 'Aucune page', 'lister_pages'),
            'evenement' => $this->retrouverParTitre(Evenement::where('entreprise_id', $u->entreprise_id), $id, $cible, 'titre_evenement', 'Aucun événement', 'lister_evenements'),
            'faq' => $this->retrouverParTitre(QuestionFaq::where('entreprise_id', $u->entreprise_id), $id, $cible, 'question', 'Aucune question', 'lister_faq'),
            'document' => $this->retrouverParTitre(Document::where('entreprise_id', $u->entreprise_id), $id, $cible, 'nom_document', 'Aucun document', 'lister_documents'),
            'formulaire' => $this->retrouverParTitre(Formulaire::where('entreprise_id', $u->entreprise_id), $id, $cible, 'titre_formulaire', 'Aucun formulaire', 'lister_formulaires'),
        };

        $precision = $this->controler($u, $type, $element);
        $libelle = match ($type) {
            'utilisateur' => $this->nomComplet($element).' — '.$element->email,
            'departement' => $element->nom_departement,
            'role' => $element->nom_role,
            'evenement' => $element->titre_evenement,
            'faq' => $element->question,
            'document' => $element->nom_document,
            'formulaire' => $element->titre_formulaire,
            default => $element->titre,
        };

        return [$element, [
            'type' => $type,
            'id' => (int) $element->getKey(),
            'cible' => $type === 'utilisateur' ? $this->nomComplet($element) : $libelle,
            'precision' => $type === 'utilisateur' ? $element->email : $precision,
        ]];
    }

    private function cibleUtilisateur(Utilisateur $u, ?int $id, ?string $cible): Utilisateur
    {
        if ($id) {
            return Utilisateur::with('role')->where('entreprise_id', $u->entreprise_id)->find($id)
                ?? throw new ToolException("Aucun compte avec l'identifiant {$id}. Appelle toi-même lister_utilisateurs pour retrouver le bon e-mail.");
        }

        return $this->trouverUtilisateur($u, (string) $cible);
    }

    private function cibleParNom(Utilisateur $u, string $classe, string $colonne, string $nom, ?int $id, ?string $cible)
    {
        $liste = $classe::where('entreprise_id', $u->entreprise_id)->get();
        $element = $id ? $liste->firstWhere('id', $id) : $this->trouverParNom($liste, $colonne, (string) $cible);
        if (! $element) {
            throw new ToolException("{$nom} « ".($cible ?? $id)." » introuvable. Disponibles : ".($liste->pluck($colonne)->implode(', ') ?: 'aucun').'.');
        }

        return $element;
    }

    private function cibleContenu(Utilisateur $u, string $type, ?int $id, ?string $cible): Contenu
    {
        return $this->trouverContenuGerable($u, $type, $id, $cible);
    }

    /** Règles métier propres à chaque type. Renvoie un détail pour le récapitulatif ; lance ToolException si refusé. */
    private function controler(Utilisateur $u, string $type, $element): ?string
    {
        switch ($type) {
            case 'utilisateur':
                if ($element->id === $u->id) {
                    throw new ToolException('Vous ne pouvez pas supprimer votre propre compte.');
                }
                if (! $this->droits->peutGerer($u, $element)) {
                    throw new ToolException('Ce compte possède des droits supérieurs aux vôtres.');
                }
                if ($this->droits->estDernierAdminActif($element)) {
                    throw new ToolException('Le dernier administrateur actif ne peut pas être supprimé.');
                }
                $liens = [
                    'contenus' => 'auteur_id', 'documents' => 'auteur_id', 'evenements' => 'auteur_id',
                    'questions_faq' => 'auteur_id', 'formulaires' => 'auteur_id', 'images' => 'auteur_id',
                    'reponses' => 'utilisateur_id', 'notifications' => 'acteur_id',
                ];
                foreach ($liens as $table => $colonne) {
                    if (DB::table($table)->where($colonne, $element->id)->exists()) {
                        throw new ToolException('Ce compte a déjà publié ou répondu dans l\'intranet : il ne peut pas être supprimé sans perdre l\'historique. Propose plutôt de le désactiver (changer_statut_utilisateur).');
                    }
                }

                return null;

            case 'departement':
                if ($element->utilisateurs()->exists()) {
                    throw new ToolException('Département non vide : les employés doivent d\'abord être réaffectés à un autre département.');
                }
                if (Departement::where('entreprise_id', $element->entreprise_id)->where('departement_parent_id', $element->id)->exists()) {
                    throw new ToolException('Ce département possède des sous-départements : supprimez-les ou réaffectez-les d\'abord.');
                }

                return null;

            case 'role':
                if ($element->role_par_defaut) {
                    throw new ToolException('Un rôle par défaut ne peut pas être supprimé.');
                }
                if (Utilisateur::where('role_id', $element->id)->exists()) {
                    throw new ToolException('Ce rôle est attribué à des comptes : ils doivent d\'abord être réaffectés à un autre rôle.');
                }
                if (! $this->droits->roleAttribuable($u, $element)) {
                    throw new ToolException('Ce rôle possède des permissions que vous ne détenez pas.');
                }

                return null;

            case 'evenement':
            case 'document':
                if (! $this->acces()->peutCibler($u, $element->visibilite, $element->departement_id)) {
                    throw new ToolException('Un Manager ne gère que les éléments de son département.');
                }
                $this->exigerAuteur($u, $element);

                return null;

            case 'formulaire':
                $this->exigerAuteur($u, $element);

                return $element->statut_formulaire;

            case 'page':
                $this->exigerAuteur($u, $element);

                return $element->statut_contenu;

            case 'faq':
                return null;

            default: // actualité, annonce, article, note de service
                $this->exigerAuteur($u, $element);

                return $element->statut_contenu;
        }
    }

    private function exigerAuteur(Utilisateur $u, $element): void
    {
        if (! $this->acces()->estAuteur($u, $element)) {
            throw new ToolException('Seul l\'auteur de cet élément peut le supprimer.');
        }
    }

    private function supprimerUtilisateur(Utilisateur $cible): void
    {
        $photo = $cible->photo;
        DB::transaction(function () use ($cible) {
            $cible->tokens()->delete();
            DB::table('lectures_notes')->where('utilisateur_id', $cible->id)->delete();
            $cible->delete();
        });
        if ($photo) {
            Storage::disk(FichiersProfil::DISQUE)->delete($photo);
        }
    }

    private function supprimerSimple($element, string $type): void
    {
        DB::transaction(function () use ($element, $type) {
            if ($type === 'role') {
                $element->permissions()->detach();
            }
            $element->delete();
        });
        if ($type === 'faq') {
            app(NotificationService::class)->retirer('faq', (int) $element->getKey());
        }
    }

    private function supprimerAvecNotification($element, string $type): void
    {
        $id = (int) $element->getKey();
        $element->delete();
        app(NotificationService::class)->retirer($type, $id);
    }

    private function supprimerDocument(Document $document): void
    {
        $id = $document->id;
        Storage::disk(FichiersProfil::DISQUE)->delete($document->fichier);
        $document->delete();
        app(NotificationService::class)->retirer('document', $id);
    }

    private function supprimerContenu(Contenu $contenu, string $type): void
    {
        $id = $contenu->id;
        $fichiers = Image::where('contenu_id', $id)->pluck('fichier')->all();
        $contenu->delete();
        app(NotificationService::class)->retirer($type, $id);
        Storage::disk(FichiersProfil::DISQUE)->delete($fichiers);
    }
}
