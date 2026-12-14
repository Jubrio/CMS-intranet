<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

class Utilisateur extends Authenticatable
{
    use HasApiTokens;

    protected $fillable = [
        'entreprise_id', 'role_id', 'departement_id', 'superieur_id',
        'nom', 'prenom', 'email', 'mot_de_passe', 'telephone', 'poste',
        'photo', 'date_embauche', 'statut_compte',
    ];

    protected $hidden = ['mot_de_passe'];

    protected $casts = ['mot_de_passe' => 'hashed', 'date_embauche' => 'date'];

    /**
     * Résultat mémorisé le temps d'une requête HTTP (et pas au-delà : un changement de rôle ou de module
     * est vu dès la requête suivante).
     */
    private function memoRequete(string $cle, callable $calcul): array
    {
        $attributs = request()->attributes;
        $cle = "utilisateur.{$this->getKey()}.{$cle}";
        if (! $attributs->has($cle)) {
            $attributs->set($cle, $calcul());
        }

        return $attributs->get($cle);
    }

    /** Permissions du rôle : une seule requête SQL par requête HTTP, quel que soit le nombre de contrôles. */
    public function aPermission(string $code): bool
    {
        $codes = $this->memoRequete('permissions', fn () => $this->role->permissions->pluck('code_permission')->all());

        return in_array($code, $codes, true);
    }

    /** Un module est-il activé pour l'entreprise de l'utilisateur ? (une seule requête SQL par requête HTTP) */
    public function moduleActif(string $code): bool
    {
        if (! $this->entreprise_id) {
            return false;
        }
        $codes = $this->memoRequete('modules', fn () => DB::table('modules_entreprise')
            ->join('modules', 'modules.id', '=', 'modules_entreprise.module_id')
            ->where('modules_entreprise.entreprise_id', $this->entreprise_id)
            ->where('modules_entreprise.module_actif', true)
            ->whereNull('modules.retire_le')
            ->pluck('modules.code_module')->all());

        return in_array($code, $codes, true);
    }

    public function getAuthPasswordName(): string
    {
        return 'mot_de_passe';
    }

    public function entreprise(): BelongsTo
    {
        return $this->belongsTo(Entreprise::class);
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function departement(): BelongsTo
    {
        return $this->belongsTo(Departement::class);
    }
}
