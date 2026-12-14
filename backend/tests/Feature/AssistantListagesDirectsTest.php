<?php

namespace Tests\Feature;

use App\Assistant\AgentService;
use App\Models\Contenu;
use App\Models\Departement;
use Illuminate\Support\Facades\Http;
use Tests\IntranetTestCase;

class AssistantListagesDirectsTest extends IntranetTestCase
{
    public function test_liste_des_utilisateurs_sans_appeler_le_modele(): void
    {
        Http::fake();
        [$entreprise, $admin] = $this->creerEntreprise('Alpha', []);
        $this->creerUtilisateur($entreprise, 'Employé', ['prenom' => 'Marc', 'nom' => 'Testeur', 'email' => 'marc@alpha.mg']);

        $res = app(AgentService::class)->envoyer($admin, null, 'Liste tous les utilisateurs');

        $this->assertStringContainsString('Testeur', $res['reponse']);
        $this->assertStringContainsString('marc@alpha.mg', $res['reponse']);
        $this->assertDatabaseHas('assistant_actions', ['outil' => 'lister_utilisateurs', 'statut' => 'executee']);
        Http::assertNothingSent();
    }

    public function test_departements_et_contenus_par_type_sans_modele(): void
    {
        Http::fake();
        [$entreprise, $admin] = $this->creerEntreprise('Alpha', ['actualites']);
        Departement::create(['entreprise_id' => $entreprise->id, 'nom_departement' => 'Finance']);
        Contenu::create(['entreprise_id' => $entreprise->id, 'auteur_id' => $admin->id, 'type_contenu' => 'actualite', 'titre' => 'Pas de travail demain', 'corps' => 'x', 'statut_contenu' => 'publie', 'visibilite' => 'entreprise', 'date_publication' => now()]);

        $a = app(AgentService::class)->envoyer($admin, null, 'Montre les actualités');
        $this->assertStringContainsString('Pas de travail demain', $a['reponse']);

        $d = app(AgentService::class)->envoyer($admin, null, 'Liste les départements');
        $this->assertStringContainsString('Finance', $d['reponse']);
        Http::assertNothingSent();
    }

    public function test_une_demande_d_action_passe_toujours_par_le_modele(): void
    {
        Http::fake(['*/api/chat' => Http::response(['message' => ['role' => 'assistant', 'content' => 'Bonjour']])]);
        [, $admin] = $this->creerEntreprise('Alpha', []);

        app(AgentService::class)->envoyer($admin, null, 'Archive la liste des actualités');
        Http::assertSentCount(1);
    }
}
