<?php

namespace App\Assistant;

/**
 * Passage entre le format interne (celui d'Ollama) et le format « OpenAI » que parlent Groq, Cerebras,
 * OpenRouter, Mistral, GitHub Models, Grok et OpenAI. Le reste de l'assistant ne voit aucune différence.
 */
class FormatOpenAi
{
    /** Messages internes -> messages OpenAI (arguments en texte JSON, identifiants d'appel). */
    public static function messages(array $messages): array
    {
        $sortie = [];
        $ids = [];
        $compteur = 0;

        foreach ($messages as $m) {
            $role = $m['role'] ?? 'user';

            if ($role === 'assistant' && ! empty($m['tool_calls'])) {
                $ids = [];
                $appels = [];
                foreach ($m['tool_calls'] as $appel) {
                    $id = 'call_'.(++$compteur);
                    $ids[] = $id;
                    $args = $appel['function']['arguments'] ?? [];
                    $appels[] = [
                        'id' => $id,
                        'type' => 'function',
                        'function' => [
                            'name' => (string) ($appel['function']['name'] ?? ''),
                            'arguments' => (is_array($args) && $args === []) || $args === null ? '{}' : (is_string($args) ? $args : json_encode($args, JSON_UNESCAPED_UNICODE)),
                        ],
                    ];
                }
                $sortie[] = ['role' => 'assistant', 'content' => ($m['content'] ?? '') === '' ? null : $m['content'], 'tool_calls' => $appels];

                continue;
            }

            if ($role === 'tool') {
                $sortie[] = ['role' => 'tool', 'tool_call_id' => array_shift($ids) ?? 'call_0', 'content' => (string) ($m['content'] ?? '')];

                continue;
            }

            $sortie[] = ['role' => $role, 'content' => (string) ($m['content'] ?? '')];
        }

        return $sortie;
    }

    /** Réponse OpenAI -> message interne {content, tool_calls[{function:{name, arguments: array}}]}. */
    public static function reponse(array $json): array
    {
        $message = $json['choices'][0]['message'] ?? [];
        $appels = [];
        foreach ($message['tool_calls'] ?? [] as $appel) {
            $args = $appel['function']['arguments'] ?? [];
            if (is_string($args)) {
                $args = json_decode($args, true) ?: [];
            }
            $appels[] = ['function' => ['name' => (string) ($appel['function']['name'] ?? ''), 'arguments' => (array) $args]];
        }

        $sortie = ['role' => 'assistant', 'content' => (string) ($message['content'] ?? '')];
        if ($appels) {
            $sortie['tool_calls'] = $appels;
        }

        return $sortie;
    }
}
