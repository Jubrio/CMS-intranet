<?php

return [

    /*
    | Assistant IA de l'administrateur : le modèle tourne en local via Ollama.
    */
    'ollama_url' => env('OLLAMA_URL', 'http://localhost:11434'),

    // « ollama » (modèle local) ou « openai » (toute API au format OpenAI : Groq, Cerebras, OpenRouter, Mistral, Grok…).
    'fournisseur' => env('ASSISTANT_FOURNISSEUR', 'ollama'),
    'api_url' => env('ASSISTANT_API_URL', 'https://api.groq.com/openai/v1'),
    'api_cle' => env('ASSISTANT_API_CLE'),

    'modele' => env('ASSISTANT_MODELE', 'qwen2.5:7b'),

    // Délai maximal d'une réponse d'Ollama, en secondes (le premier appel charge le modèle en mémoire).
    'delai' => (int) env('ASSISTANT_DELAI', 180),

    // Garde le modèle en mémoire entre deux messages : évite le rechargement (long) à chaque question.
    'keep_alive' => env('ASSISTANT_KEEP_ALIVE', '30m'),

    // Nombre maximal d'allers-retours modèle <-> outils pour un seul message de l'administrateur.
    'max_tours' => 5,

    // Nombre de messages précédents renvoyés au modèle pour qu'il suive la conversation.
    'historique' => 20,

    // Mode formulaire : le modèle choisit l'action, la personne vérifie et complète les champs avant confirmation.
    'formulaires' => (bool) env('ASSISTANT_FORMULAIRES', false),

];
