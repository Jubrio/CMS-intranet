<?php

namespace Tests\Unit;

use App\Assistant\FormatOpenAi;
use App\Assistant\OutilsPertinents;
use PHPUnit\Framework\TestCase;

class FormatOpenAiTest extends TestCase
{
    public function test_les_messages_avec_appel_d_outil_sont_convertis(): void
    {
        $m = FormatOpenAi::messages([
            ['role' => 'system', 'content' => 'S'],
            ['role' => 'user', 'content' => 'Liste'],
            ['role' => 'assistant', 'content' => '', 'tool_calls' => [['function' => ['name' => 'lister_departements', 'arguments' => new \stdClass]], ['function' => ['name' => 'lister_utilisateurs', 'arguments' => ['role' => 'RH']]]]],
            ['role' => 'tool', 'tool_name' => 'lister_departements', 'content' => '{"a":1}'],
            ['role' => 'tool', 'tool_name' => 'lister_utilisateurs', 'content' => '{"b":2}'],
        ]);

        $this->assertNull($m[2]['content']);
        $this->assertSame('{}', $m[2]['tool_calls'][0]['function']['arguments']);
        $this->assertSame('{"role":"RH"}', $m[2]['tool_calls'][1]['function']['arguments']);
        $this->assertSame($m[2]['tool_calls'][0]['id'], $m[3]['tool_call_id']);
        $this->assertSame($m[2]['tool_calls'][1]['id'], $m[4]['tool_call_id']);
    }

    public function test_la_reponse_est_ramenee_au_format_interne(): void
    {
        $r = FormatOpenAi::reponse(['choices' => [['message' => ['content' => null, 'tool_calls' => [['id' => 'x', 'function' => ['name' => 'lister_faq', 'arguments' => '{"recherche":"congé"}']]]]]]]);
        $this->assertSame('lister_faq', $r['tool_calls'][0]['function']['name']);
        $this->assertSame(['recherche' => 'congé'], $r['tool_calls'][0]['function']['arguments']);

        $t = FormatOpenAi::reponse(['choices' => [['message' => ['content' => 'Bonjour']]]]);
        $this->assertSame('Bonjour', $t['content']);
        $this->assertArrayNotHasKey('tool_calls', $t);
    }

    public function test_seuls_les_outils_du_domaine_sont_envoyes(): void
    {
        $s = array_map(fn ($n) => ['function' => ['name' => $n]], ['lister_utilisateurs', 'creer_utilisateur', 'reinitialiser_mot_de_passe', 'creer_evenement', 'publier_contenu']);

        $noms = fn ($l) => array_map(fn ($x) => $x['function']['name'], $l);
        $this->assertSame(['creer_evenement'], $noms(OutilsPertinents::filtrer($s, 'Crée un événement')));
        $this->assertSame(['lister_utilisateurs', 'creer_utilisateur', 'reinitialiser_mot_de_passe'], $noms(OutilsPertinents::filtrer($s, 'Réinitialise le mot de passe de Marc')));
        $this->assertCount(5, OutilsPertinents::filtrer($s, 'oui, le 15 décembre'));
    }
}
