<?php

namespace App\Services;

use App\Models\Contenu;
use App\Models\Utilisateur;

class AccesContenus
{
    public function autorise(Utilisateur $u, string $type, string $action): bool
    {
        if (! $u->entreprise_id || ! isset(Contenu::MODULES[$type])) {
            return false;
        }
        $module = Contenu::MODULES[$type];

        return $u->moduleActif($module) && $u->aPermission($module.'.'.$action);
    }

    public function estManager(Utilisateur $u): bool
    {
        return $u->role->role_par_defaut && $u->role->nom_role === 'Manager';
    }

    public function estAuteur(Utilisateur $u, \Illuminate\Database\Eloquent\Model $c): bool
    {
        return (int) $c->auteur_id === (int) $u->id;
    }

    /** Seul l'auteur d'un élément peut le modifier, le publier, l'archiver ou le supprimer. */
    public function exigerAuteur(Utilisateur $u, \Illuminate\Database\Eloquent\Model $c): void
    {
        if (! $this->estAuteur($u, $c)) {
            abort(403, "Seul l'auteur peut modifier, publier, archiver ou supprimer cet élément.");
        }
    }

    public function peutCibler(Utilisateur $u, string $visibilite, ?int $departementId): bool
    {
        if (! $this->estManager($u)) {
            return true;
        }

        return $visibilite === 'departement'
            && $u->departement_id !== null
            && (int) $departementId === (int) $u->departement_id;
    }
}
