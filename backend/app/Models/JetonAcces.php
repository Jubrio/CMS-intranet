<?php

namespace App\Models;

use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Jeton d'accès Sanctum qui n'écrit « last_used_at » en base qu'une fois par minute au plus.
 * Sanctum l'enregistre sinon à CHAQUE requête authentifiée : une écriture SQL (avec fsync) par appel API,
 * ce qui ralentit chaque écran. La précision d'une minute suffit à la déconnexion pour inactivité.
 */
class JetonAcces extends PersonalAccessToken
{
    protected $table = 'personal_access_tokens';

    private const PAS_ENREGISTREMENT_SECONDES = 60;

    public function save(array $options = []): bool
    {
        $modifs = $this->getDirty();
        if ($this->exists && array_keys($modifs) === ['last_used_at']) {
            $avant = $this->getOriginal('last_used_at');
            if ($avant && Carbon::parse($avant)->gt(now()->subSeconds(self::PAS_ENREGISTREMENT_SECONDES))) {
                return true;
            }
        }

        return parent::save($options);
    }
}
