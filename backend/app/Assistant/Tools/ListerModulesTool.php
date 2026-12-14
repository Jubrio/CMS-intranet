<?php

namespace App\Assistant\Tools;

use App\Models\Module;
use App\Models\ModuleEntreprise;
use App\Models\Utilisateur;
use Illuminate\Support\Facades\Validator;

class ListerModulesTool implements ToolInterface
{
    use OutilsOrganisation;

    public function name(): string
    {
        return 'lister_modules';
    }

    public function schema(): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $this->name(),
                'description' => "Liste les modules de l'intranet (actualités, annonces, documents, calendrier, FAQ, formulaires, annuaire…) et dit lesquels sont activés ou non pour l'entreprise.",
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'statut' => ['type' => 'string', 'enum' => ['actif', 'inactif'], 'description' => 'Ne garder que les modules actifs ou inactifs (facultatif)'],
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
        return $this->aPermission($utilisateur, 'personnalisation.modules') || $this->aPermission($utilisateur, 'utilisateurs.gerer');
    }

    public function validate(Utilisateur $utilisateur, array $params): array
    {
        $validateur = Validator::make($this->renseignes($params), ['statut' => ['nullable', 'in:actif,inactif']]);
        if ($validateur->fails()) {
            throw new ToolException('Données invalides : '.implode(' ', $validateur->errors()->all()));
        }

        return $validateur->validated();
    }

    public function summary(array $params): string
    {
        return 'Lister les modules.';
    }

    public function execute(Utilisateur $utilisateur, array $params): array
    {
        if (! $this->authorize($utilisateur)) {
            throw new ToolException('Action non autorisée pour votre rôle.');
        }
        $f = $this->validate($utilisateur, $params);

        $etats = ModuleEntreprise::where('entreprise_id', $utilisateur->entreprise_id)->pluck('module_actif', 'module_id');
        $tous = Module::auCatalogue()->orderByDesc('module_obligatoire')->orderBy('nom_module')->get()
            ->map(fn (Module $m) => [
                'nom' => $m->nom_module,
                'code' => $m->code_module,
                'statut' => ($etats[$m->id] ?? false) ? 'actif' : 'inactif',
                'obligatoire' => $m->module_obligatoire ? 'obligatoire' : null,
                'description' => $m->description_module,
            ]);

        $actifs = $tous->where('statut', 'actif')->count();
        $liste = isset($f['statut']) ? $tous->where('statut', $f['statut'])->values() : $tous;

        return [
            'message' => "{$actifs} module(s) actif(s) sur {$tous->count()}.",
            'donnees' => ['total' => $tous->count(), 'actifs' => $actifs, 'modules' => $liste->all()],
            'secret' => null,
        ];
    }
}
