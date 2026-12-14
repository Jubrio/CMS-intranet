<?php

namespace Tests\Feature;

use App\Assistant\AgentService;
use App\Assistant\OutilsPertinents;
use App\Assistant\ToolRegistry;
use App\Assistant\Tools\ListerModulesTool;
use App\Assistant\Tools\RechercherIntranetTool;
use App\Assistant\Tools\SupprimerElementTool;
use App\Assistant\Tools\ToolException;
use App\Models\Departement;
use App\Models\Evenement;
use App\Models\Module;
use App\Models\QuestionFaq;
use App\Models\Role;
use App\Models\Utilisateur;
use Illuminate\Support\Facades\Http;
use Tests\IntranetTestCase;

class AssistantSuppressionRechercheTest extends IntranetTestCase
{
    private const MODULES = ['calendrier', 'evenements', 'faq'];

    private function evenement($entreprise, $auteur, string $titre = 'Réunion'): Evenement
    {
        return Evenement::create([
            'entreprise_id' => $entreprise->id, 'auteur_id' => $auteur->id, 'titre_evenement' => $titre,
            'date_debut' => now()->addDays(2)->setTime(9, 0), 'date_fin' => now()->addDays(2)->setTime(10, 0),
            'visibilite' => 'entreprise',
        ]);
    }

    // ---- suppression ------------------------------------------------------------

    public function test_supprimer_un_evenement_par_son_titre(): void
    {
        [$entreprise, $admin] = $this->creerEntreprise('Alpha', self::MODULES);
        $evenement = $this->evenement($entreprise, $admin, 'Séminaire annuel');
        $outil = app(SupprimerElementTool::class);

        $p = $outil->validate($admin, ['type' => 'evenement', 'cible' => 'séminaire']);
        $this->assertStringContainsString('irréversible', $outil->summary($p));
        $this->assertDatabaseHas('evenements', ['id' => $evenement->id]); // rien n'est supprimé avant exécution

        $r = $outil->execute($admin, $p);
        $this->assertStringContainsString('supprimé', $r['message']);
        $this->assertDatabaseMissing('evenements', ['id' => $evenement->id]);
    }

    public function test_seul_l_auteur_peut_supprimer_un_evenement(): void
    {
        [$entreprise, $admin] = $this->creerEntreprise('Alpha', self::MODULES);
        $autreAdmin = $this->creerUtilisateur($entreprise, 'Administrateur');
        $this->evenement($entreprise, $autreAdmin, 'Fête');

        $this->expectException(ToolException::class);
        app(SupprimerElementTool::class)->validate($admin, ['type' => 'evenement', 'cible' => 'Fête']);
    }

    public function test_supprimer_un_compte_sans_historique(): void
    {
        [$entreprise, $admin] = $this->creerEntreprise('Alpha');
        $jean = $this->creerUtilisateur($entreprise, 'Employé', ['prenom' => 'Jean', 'nom' => 'Rakoto', 'email' => 'jean@alpha.mg']);
        $outil = app(SupprimerElementTool::class);

        $p = $outil->validate($admin, ['type' => 'utilisateur', 'cible' => 'jean@alpha.mg']);
        $this->assertStringContainsString('jean@alpha.mg', $outil->summary($p));
        $outil->execute($admin, $p);

        $this->assertDatabaseMissing('utilisateurs', ['id' => $jean->id]);
    }

    public function test_un_compte_avec_historique_ne_se_supprime_pas(): void
    {
        [$entreprise, $admin] = $this->creerEntreprise('Alpha', self::MODULES);
        $jean = $this->creerUtilisateur($entreprise, 'Employé', ['email' => 'jean@alpha.mg']);
        $this->evenement($entreprise, $jean);

        try {
            app(SupprimerElementTool::class)->validate($admin, ['type' => 'utilisateur', 'cible' => 'jean@alpha.mg']);
            $this->fail('La suppression aurait dû être refusée.');
        } catch (ToolException $e) {
            $this->assertStringContainsString('désactiver', $e->getMessage());
        }
        $this->assertDatabaseHas('utilisateurs', ['id' => $jean->id]);
    }

    public function test_on_ne_supprime_pas_son_propre_compte(): void
    {
        [, $admin] = $this->creerEntreprise('Alpha');

        $this->expectException(ToolException::class);
        app(SupprimerElementTool::class)->validate($admin, ['type' => 'utilisateur', 'cible' => $admin->email]);
    }

    public function test_un_departement_non_vide_est_refuse_puis_vide_supprime(): void
    {
        [$entreprise, $admin] = $this->creerEntreprise('Alpha');
        $finance = Departement::create(['entreprise_id' => $entreprise->id, 'nom_departement' => 'Finance']);
        $employe = $this->creerUtilisateur($entreprise, 'Employé', ['departement_id' => $finance->id]);
        $outil = app(SupprimerElementTool::class);

        try {
            $outil->validate($admin, ['type' => 'departement', 'cible' => 'finance']);
            $this->fail('Département non vide : refus attendu.');
        } catch (ToolException) {
            $this->assertDatabaseHas('departements', ['id' => $finance->id]);
        }

        $employe->update(['departement_id' => null]);
        $outil->execute($admin, $outil->validate($admin, ['type' => 'departement', 'cible' => 'finance']));
        $this->assertDatabaseMissing('departements', ['id' => $finance->id]);
    }

    public function test_un_role_par_defaut_ne_se_supprime_pas(): void
    {
        [, $admin] = $this->creerEntreprise('Alpha');

        $this->expectException(ToolException::class);
        app(SupprimerElementTool::class)->validate($admin, ['type' => 'role', 'cible' => 'RH']);
    }

    public function test_supprimer_une_question_faq(): void
    {
        [$entreprise, $admin] = $this->creerEntreprise('Alpha', self::MODULES);
        $faq = QuestionFaq::create(['entreprise_id' => $entreprise->id, 'auteur_id' => $admin->id, 'question' => 'Comment poser un congé ?', 'reponse' => 'Via le formulaire.', 'categorie' => 'RH']);
        $outil = app(SupprimerElementTool::class);

        $outil->execute($admin, $outil->validate($admin, ['type' => 'faq', 'cible' => 'poser un congé']));
        $this->assertDatabaseMissing('questions_faq', ['id' => $faq->id]);
    }

    public function test_module_desactive_interdit_la_suppression(): void
    {
        [$entreprise, $admin] = $this->creerEntreprise('Alpha'); // FAQ non activée
        QuestionFaq::create(['entreprise_id' => $entreprise->id, 'auteur_id' => $admin->id, 'question' => 'Q ?', 'reponse' => 'R', 'categorie' => 'x']);

        $this->expectException(ToolException::class);
        app(SupprimerElementTool::class)->validate($admin, ['type' => 'faq', 'cible' => 'Q']);
    }

    public function test_un_employe_ne_voit_ni_suppression_ni_recherche(): void
    {
        [$entreprise] = $this->creerEntreprise('Alpha', self::MODULES);
        $employe = $this->creerUtilisateur($entreprise, 'Employé');

        $noms = collect(app(ToolRegistry::class)->schemasPour($employe))->pluck('function.name')->all();
        $this->assertNotContains('supprimer_element', $noms);
        $this->assertNotContains('rechercher_intranet', $noms);
    }

    public function test_l_administrateur_voit_les_nouveaux_outils(): void
    {
        [, $admin] = $this->creerEntreprise('Alpha', self::MODULES);

        $noms = collect(app(ToolRegistry::class)->schemasPour($admin))->pluck('function.name')->all();
        foreach (['supprimer_element', 'rechercher_intranet', 'lister_modules', 'lister_roles'] as $nom) {
            $this->assertContains($nom, $noms);
        }
    }

    // ---- recherche --------------------------------------------------------------

    public function test_rechercher_un_utilisateur_par_prenom_et_par_nom_complet(): void
    {
        [$entreprise, $admin] = $this->creerEntreprise('Alpha');
        $this->creerUtilisateur($entreprise, 'Employé', ['prenom' => 'Jean', 'nom' => 'Rakoto', 'email' => 'jean@alpha.mg', 'poste' => 'Comptable']);
        $outil = app(RechercherIntranetTool::class);

        $r = $outil->execute($admin, ['recherche' => 'jean']);
        $this->assertSame('jean@alpha.mg', $r['donnees']['utilisateurs'][0]['email']);
        $this->assertSame('Comptable', $r['donnees']['utilisateurs'][0]['poste']);

        $r2 = $outil->execute($admin, ['recherche' => 'Jean Rakoto']);
        $this->assertSame(1, count($r2['donnees']['utilisateurs']));
    }

    public function test_rechercher_dans_la_faq_et_les_evenements(): void
    {
        [$entreprise, $admin] = $this->creerEntreprise('Alpha', self::MODULES);
        QuestionFaq::create(['entreprise_id' => $entreprise->id, 'auteur_id' => $admin->id, 'question' => 'Horaires ?', 'reponse' => 'Le bureau ouvre à 8h.', 'categorie' => 'Général']);
        $this->evenement($entreprise, $admin, 'Réunion horaires');

        $r = app(RechercherIntranetTool::class)->execute($admin, ['recherche' => 'horaires']);

        $this->assertArrayHasKey('faq', $r['donnees']);
        $this->assertArrayHasKey('evenements', $r['donnees']);
    }

    public function test_recherche_sans_resultat(): void
    {
        [, $admin] = $this->creerEntreprise('Alpha', self::MODULES);

        $r = app(RechercherIntranetTool::class)->execute($admin, ['recherche' => 'zzzintrouvable']);

        $this->assertSame(0, $r['donnees']['total']);
        $this->assertStringContainsString('Aucun résultat', $r['message']);
    }

    public function test_la_recherche_reste_dans_l_entreprise(): void
    {
        [, $admin] = $this->creerEntreprise('Alpha');
        [$autre] = $this->creerEntreprise('Beta');
        $this->creerUtilisateur($autre, 'Employé', ['prenom' => 'Jeanne', 'nom' => 'Autre', 'email' => 'jeanne@beta.mg']);

        $r = app(RechercherIntranetTool::class)->execute($admin, ['recherche' => 'jeanne']);

        $this->assertSame(0, $r['donnees']['total']);
    }

    // ---- modules, rôles ----------------------------------------------------------

    public function test_modules_actifs(): void
    {
        [, $admin] = $this->creerEntreprise('Alpha', ['faq']);

        $r = app(ListerModulesTool::class)->execute($admin, ['statut' => 'actif']);
        $codes = collect($r['donnees']['modules'])->pluck('code')->all();

        $this->assertContains('faq', $codes);
        $this->assertNotContains('calendrier', $codes);
    }

    public function test_liste_directe_des_modules_sans_appeler_le_modele(): void
    {
        Http::fake();
        [, $admin] = $this->creerEntreprise('Alpha', ['faq']);

        $res = app(AgentService::class)->envoyer($admin, null, 'quelles sont les modules activer sur l\'intranet');

        $this->assertStringContainsString(Module::where('code_module', 'faq')->value('nom_module'), $res['reponse']);
        Http::assertNothingSent();
    }

    public function test_liste_directe_des_roles(): void
    {
        Http::fake();
        [, $admin] = $this->creerEntreprise('Alpha');

        $res = app(AgentService::class)->envoyer($admin, null, 'Liste les rôles');

        $this->assertStringContainsString('Administrateur', $res['reponse']);
        Http::assertNothingSent();
    }

    // ---- domaine de l'intranet ---------------------------------------------------

    public function test_le_modele_recoit_la_regle_hors_domaine(): void
    {
        Http::fake(['*/api/chat' => Http::response(['message' => ['role' => 'assistant', 'content' => AgentService::HORS_DOMAINE]])]);
        [, $admin] = $this->creerEntreprise('Alpha');

        $res = app(AgentService::class)->envoyer($admin, null, 'Quelle est la capitale de la France ?');

        $this->assertStringContainsString('hors du domaine de l\'intranet', $res['reponse']);
        Http::assertSent(fn ($requete) => str_contains(json_encode($requete['messages']), 'hors du domaine de l\'intranet'));
    }

    // ---- choix des outils envoyés au modèle ---------------------------------------

    public function test_l_outil_de_suppression_n_est_envoye_que_pour_une_demande_de_suppression(): void
    {
        [, $admin] = $this->creerEntreprise('Alpha', self::MODULES);
        $schemas = app(ToolRegistry::class)->schemasPour($admin);
        $noms = fn (string $texte) => collect(OutilsPertinents::filtrer($schemas, $texte))->pluck('function.name')->all();

        $this->assertContains('supprimer_element', $noms("Supprime l'événement Séminaire"));
        $this->assertNotContains('supprimer_element', $noms("Modifie l'événement Séminaire"));
        $this->assertContains('rechercher_intranet', $noms('Existe-t-il un utilisateur Jean ?'));
        $this->assertContains('lister_modules', $noms('Quels modules sont activés ?'));
        $this->assertContains('lister_roles', $noms('Quels sont les rôles ?'));
    }

    public function test_les_roles_sont_ceux_de_l_entreprise_pour_la_suppression(): void
    {
        [$entreprise, $admin] = $this->creerEntreprise('Alpha');
        $perso = Role::create(['entreprise_id' => $entreprise->id, 'nom_role' => 'Stagiaire', 'role_par_defaut' => false]);
        $outil = app(SupprimerElementTool::class);

        $outil->execute($admin, $outil->validate($admin, ['type' => 'role', 'cible' => 'stagiaire']));

        $this->assertDatabaseMissing('roles', ['id' => $perso->id]);
        $this->assertSame(0, Utilisateur::where('role_id', $perso->id)->count());
    }
}
