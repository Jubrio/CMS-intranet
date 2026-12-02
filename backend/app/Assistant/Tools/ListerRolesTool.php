<?php

namespace App\Assistant\Tools;

use App\Models\Role;
use App\Models\Utilisateur;
use Illuminate\Support\Facades\Validator;

class ListerRolesTool implements ToolInterface
{
    use OutilsOrganisation;
    use ResoutParNom;

    public function name(): string
    {
        return 'lister_roles';
    }

    public function schema(): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $this->name(),
                'description' => "Liste les rôles de l'entreprise avec leur nombre de comptes. Avec le paramètre role, donne aussi les permissions de ce rôle.",
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'role' => ['type' => 'string', 'description' => 'Nom d\'un rôle dont on veut les permissions (facultatif)'],
                    ],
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
        return $this->aPermission($utilisateur, 'roles.gerer') || $this->aPermission($utilisateur, 'utilisateurs.gerer');
    }

    public function validate(Utilisateur $utilisateur, array $params): array
    {
        $validateur = Validator::make($this->renseignes($params), ['role' => ['nullable', 'string', 'max:100']]);
        if ($validateur->fails()) {
            throw new ToolException('Données invalides : '.implode(' ', $validateur->errors()->all()));
        }

        return $validateur->validated();
    }

    public function summary(array $params): string
    {
        return 'Lister les rôles.';
    }

    public function execute(Utilisateur $utilisateur, array $params): array
    {
        if (! $this->authorize($utilisateur)) {
            throw new ToolException('Action non autorisée pour votre rôle.');
        }
        $f = $this->validate($utilisateur, $params);

        $roles = Role::where('entreprise_id', $utilisateur->entreprise_id)->withCount('permissions')->orderBy('nom_role')->get();
        $comptes = Utilisateur::where('entreprise_id', $utilisateur->entreprise_id)->selectRaw('role_id, count(*) as n')->groupBy('role_id')->pluck('n', 'role_id');

        $lignes = $roles->map(fn (Role $r) => [
            'nom' => $r->nom_role,
            'nb_comptes' => (int) ($comptes[$r->id] ?? 0),
            'nb_permissions' => $r->permissions_count,
            'type' => $r->role_par_defaut ? 'par défaut' : 'personnalisé',
        ])->all();

        $donnees = ['roles' => $lignes];
        if (isset($f['role'])) {
            $role = $this->trouverParNom($roles, 'nom_role', $f['role']);
            if (! $role) {
                throw new ToolException("Rôle « {$f['role']} » introuvable. Rôles disponibles : ".$roles->pluck('nom_role')->implode(', ').'.');
            }
            $donnees['permissions_du_role'] = $role->nom_role.' : '.($role->permissions()->pluck('code_permission')->implode(', ') ?: 'aucune');
        }

        return ['message' => count($lignes).' rôle(s).', 'donnees' => $donnees, 'secret' => null];
    }
}
