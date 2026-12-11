# Confluence RAG – Backend

## 1. Présentation

Package Laravel (`elsan/confluence-rag`) qui fournit le moteur **RAG** (Retrieval-Augmented Generation) du chatbot ELSAN :

1. **Synchronisation** : récupération des pages d'un espace Confluence, découpage en chunks, génération des embeddings (Azure AI) et stockage dans PostgreSQL / pgvector.
2. **Question / réponse** : recherche hybride (vectorielle + full-text) puis génération d'une réponse sourcée par un modèle Azure AI.

Le dossier contient le package et un *workbench* (Orchestra Testbench) qui permet de le faire tourner comme une application Laravel standalone (cf. [section 6](#6-développement)).

## 2. Prérequis

- PHP ^8.1
- Laravel 10 à 13
- PostgreSQL avec l'extension `pgvector`
- Un accès Azure AI (modèles de chat et d'embeddings)
- Un compte et un token d'API Confluence Cloud

## 3. Installation et configuration dans un projet Laravel

### Installation

```bash
composer require elsan/confluence-rag
```

Le service provider est auto-découvert.

### Variables d'environnement

À renseigner dans le `.env` de l'application :

```dotenv
CONFLUENCERAG_AZURE_ENDPOINT=https://<resource>.services.ai.azure.com
CONFLUENCERAG_AZURE_API_KEY=<clé API Azure>
CONFLUENCERAG_AZURE_GENERATIVE_MODEL=<modèle de chat, ex. gpt-5.5>
CONFLUENCERAG_AZURE_API_VERSION=2024-05-01-preview
CONFLUENCERAG_AZURE_EMBEDDING_MODEL=text-embedding-3-large

CONFLUENCERAG_CONFLUENCE_BASE_URL=https://<organisation>.atlassian.net
CONFLUENCERAG_CONFLUENCE_EMAIL=<email du compte Atlassian>
CONFLUENCERAG_CONFLUENCE_API_TOKEN=<token API Atlassian>
```

| Variable | Rôle |
|---|---|
| `CONFLUENCERAG_AZURE_ENDPOINT` | URL de la ressource Azure AI |
| `CONFLUENCERAG_AZURE_API_KEY` | Clé d'API Azure |
| `CONFLUENCERAG_AZURE_GENERATIVE_MODEL` | Modèle utilisé pour générer les réponses |
| `CONFLUENCERAG_AZURE_API_VERSION` | Version de l'API Azure |
| `CONFLUENCERAG_AZURE_EMBEDDING_MODEL` | Modèle d'embeddings (dimension forcée à 1024) |
| `CONFLUENCERAG_CONFLUENCE_BASE_URL` | URL de l'instance Confluence Cloud |
| `CONFLUENCERAG_CONFLUENCE_EMAIL` | Email du compte (auth basique) |
| `CONFLUENCERAG_CONFLUENCE_API_TOKEN` | Token API Atlassian |

> ⚠️ Ne jamais commiter de secrets.

La configuration du package peut être publiée dans l'application :

```bash
php artisan vendor:publish --tag=confluencerag-config
```

### Migrations

Les migrations (extension `pgvector` + table `confluenceChunk`) ne sont pas chargées automatiquement : il faut les publier puis les exécuter, sur une base PostgreSQL disposant de l'extension `pgvector`.

```bash
php artisan vendor:publish --tag=confluencerag-migrations
php artisan migrate
```

## 4. Fonctionnement

### Pipeline d'ingestion – `ConfluenceService`

- `fetchChunks($spaceKey)` : parcourt l'API REST Confluence (`/wiki/rest/api/content`, pages `current`, pagination par 50), nettoie le HTML (`body.storage`) puis découpe le texte en chunks de **600 mots** avec **80 mots de chevauchement**.
- `syncSpace($spaceKey, $force = false)` : ignore les chunks dont `confluenceUpdatedAt` n'a pas changé (sauf si `$force` vaut `true`, ce qui ré-indexe tout), calcule les embeddings par lots de 100 et fait un *upsert* (`ON CONFLICT ("pageId", "chunkIndex")`).
- Le texte vectorisé est `"{pageTitle}\n\n{content}"` : le titre de la page fait partie de l'embedding, ce qui aide les questions qui ciblent une page par son titre. La colonne `content` stockée reste le texte du chunk seul.

> Après un changement de la règle de construction du texte vectorisé, ré-indexer avec `syncSpace($spaceKey, true)` : sans `force`, les chunks inchangés conservent leur ancien embedding.

> Les pages supprimées ou raccourcies dans Confluence ne sont pas purgées de la base : les chunks obsolètes restent présents.

### Pipeline de réponse – `RagService::ask($spaceKey, $question, $history = [])`

Le paramètre `$spaceKey` (ex. `DT`) restreint la recherche aux chunks de cet espace Confluence (filtre sur `spaceKey`, pour les recherches vectorielle et full-text).

1. **Requête de récupération** : pour les questions de suivi, les 300 premiers caractères de la dernière réponse de l'assistant sont préfixés à la question.
2. **Embedding** de la requête (Azure, 1024 dimensions).
3. **Recherche hybride**, fusionnée par *Reciprocal Rank Fusion* (k = 60), top 20 :
   - vectorielle : distance cosinus `<=>`, sans seuil de similarité (seuls les `TOP_K * 2` plus proches sont retenus, le classement final est laissé au RRF) ;
   - full-text PostgreSQL en configuration `french` (`websearch_to_tsquery`) sur titre + contenu.
4. **Génération** : le modèle reçoit les sources, l'historique et la question, et répond en JSON (`answer` en markdown + `usedSourceIndices`).
5. **Sources** : seules les pages réellement utilisées sont renvoyées, dédupliquées par `pageId`.

Sans seuil de similarité, la recherche vectorielle renvoie toujours des chunks dès que l'espace n'est pas vide : la réponse par défaut (« Je n'ai pas trouvé d'information pertinente… », sans appel au modèle génératif) n'est donc renvoyée que si aucun chunk n'existe pour l'espace. C'est le prompt système qui demande au modèle de signaler une information absente du contexte.

### Base de données

Table `confluenceChunk` (colonnes en camelCase) :

| Colonne | Type |
|---|---|
| `id` | bigint |
| `pageId`, `pageTitle`, `spaceKey`, `pageUrl` | string |
| `content` | text |
| `chunkIndex` | integer (unique avec `pageId`) |
| `confluenceUpdatedAt` | timestamp |
| `embedding` | `vector(1024)` |
| `createdAt`, `updatedAt` | datetime |

Index : `ivfflat` (cosinus) sur `embedding`, GIN full-text `french` sur `pageTitle || content`.

> La dimension 1024 est liée à la constante `EMBEDDING_DIMENSIONS` de `RagService` : changer de modèle d'embeddings nécessite de migrer la colonne et de ré-indexer.

## 5. Exemples d'intégration dans un projet Laravel

```php
use Elsan\ConfluenceRag\Services\ConfluenceService;
use Elsan\ConfluenceRag\Services\RagService;

// Indexation
app(ConfluenceService::class)->syncSpace('DT');

// Question sur un espace donné (avec historique optionnel)
$result = app(RagService::class)->ask('DT', 'Ma question', [
    ['role' => 'user', 'content' => '…'],
    ['role' => 'assistant', 'content' => '…'],
]);
// $result['answer'], $result['sources'], $result['usage']
```

## 6. Développement

### 6.1 Installation du workbench

Prérequis supplémentaires : Composer et Docker (pour PostgreSQL + pgvector).

```bash
cd backend
composer install
```

### 6.2 Configuration

Le workbench lit ses variables dans `workbench/.env` (ignoré par git). Y renseigner les variables `CONFLUENCERAG_*` décrites en [section 3](#variables-denvironnement), ainsi que la variable propre au workbench :

```dotenv
WORKBENCH_CONFLUENCE_SPACE_KEY=<clé de l'espace Confluence, ex. DT>
```

| Variable | Rôle |
|---|---|
| `WORKBENCH_CONFLUENCE_SPACE_KEY` | Clé de l'espace Confluence synchronisé et interrogé par le workbench (lue via `config('workbench.confluence_space_key')`, vide par défaut) |

> ⚠️ `workbench/.env` est dans le `.gitignore` : ne jamais commiter de secrets.

### 6.3 Démarrage du workbench

```bash
composer db:up      # démarre PostgreSQL + pgvector (docker compose)
composer build      # db-wipe + migrate-fresh via le workbench
composer serve      # lance le serveur sur http://127.0.0.1:8000
```

La base `chatbot` est exposée sur `127.0.0.1:5432` (utilisateur `postgres`, mot de passe `secret`, cf. [docker-compose.yml](docker-compose.yml) et [testbench.yaml](testbench.yaml)).

Pour arrêter la base : `composer db:down`.

### 6.4 Commandes Artisan

Définies dans [workbench/routes/console.php](workbench/routes/console.php), à lancer via Testbench :

```bash
# Synchronise l'espace Confluence défini par WORKBENCH_CONFLUENCE_SPACE_KEY (indexation incrémentale)
vendor/bin/testbench confluence-sync

# Pose une question en ligne de commande
vendor/bin/testbench ask
```

### 6.5 API HTTP du workbench

Définie dans [workbench/routes/api.php](workbench/routes/api.php) :

```http
POST /ask
Content-Type: application/json

{ "question": "Comment demander un accès VPN ?" }
```

Réponse :

```json
{
  "answer": "Réponse en markdown…",
  "sources": [
    { "title": "Titre de la page", "url": "https://…/wiki/spaces/DT/pages/123" }
  ],
  "usage": { "promptTokens": 1234, "completionTokens": 256, "totalTokens": 1490 }
}
```

Dans le workbench, l'espace interrogé est défini par `WORKBENCH_CONFLUENCE_SPACE_KEY` ; en dehors du workbench, `RagService::ask()` prend la clé d'espace en premier argument.

Le CORS est ouvert à tous les chemins dans le workbench pour permettre l'appel depuis le frontend (`../front`).

### 6.6 Scripts Composer

| Script | Description |
|---|---|
| `composer db:up` / `db:down` | Démarre / arrête PostgreSQL + pgvector |
| `composer build` | Prépare le workbench et migre la base à zéro |
| `composer serve` | Lance le serveur de développement |
| `composer clear` | Purge le squelette Laravel temporaire généré par Testbench (`testbench package:purge-skeleton`) ; exécuté automatiquement après chaque `composer dump-autoload` et avant `composer test` |
| `composer test` | Lance la suite de tests Pest |

### 6.7 Architecture

```
backend/
├── config/confluencerag.php          # Configuration (variables d'env)
├── database/migrations/              # Extension pgvector + table confluenceChunk
├── src/
│   ├── ConfluenceRagServiceProvider.php
│   ├── Models/ConfluenceChunk.php
│   └── Services/
│       ├── ConfluenceService.php     # Ingestion Confluence → chunks → embeddings
│       └── RagService.php            # Recherche hybride + génération de réponse
├── tests/                            # Pest / Orchestra Testbench
└── workbench/                        # Application Laravel de démonstration
```

### 6.8 Tests

```bash
composer test
```

Utilise Pest et Orchestra Testbench (cf. [phpunit.xml.dist](phpunit.xml.dist)).

## 7. Évolutions possibles

- **Recherche full-text en OU** : `websearch_to_tsquery` combine tous les termes avec un ET, donc une question comme « quel est le contenu du sprint tech ? » ne trouve rien côté full-text dès qu'un mot (« quel », « contenu ») est absent du chunk. Retirer les mots vides de la question et construire une tsquery en OU (`sprint | tech | contenu`), classée par `ts_rank`, permettrait à la branche lexicale de contribuer au RRF.
- **Nettoyage du texte à l'ingestion** : supprimer les résidus d'export Confluence (`:emoji:code`, codes couleur `#XXXXXX`, statuts `complete`/`incomplete`, nombres isolés) qui diluent les embeddings.
