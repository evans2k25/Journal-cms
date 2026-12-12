<?php

require_once __DIR__ . '/../../app/config/config.php';
require_once __DIR__ . '/../../app/config/database.php';
require_once __DIR__ . '/../../helpers/auth.php';

requireLogin();

$database = new Database();
$db = $database->connect();

$error = '';

/*
|--------------------------------------------------------------------------
| Vérification de l'ID
|--------------------------------------------------------------------------
*/

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);

if (!$id) {
    header('Location: index.php');
    exit;
}

/*
|--------------------------------------------------------------------------
| Fonctions
|--------------------------------------------------------------------------
*/

function generateArticleSlug(string $text): string
{
    $text = trim($text);

    $text = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
    $text = strtolower($text);

    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    $text = trim($text, '-');

    return $text ?: 'article';
}

function uniqueArticleSlug(PDO $db, string $slug, int $articleId): string
{
    $originalSlug = $slug;
    $counter = 1;

    while (true) {
        $stmt = $db->prepare("
            SELECT id
            FROM articles
            WHERE slug = :slug
            AND id != :id
            LIMIT 1
        ");

        $stmt->execute([
            ':slug' => $slug,
            ':id' => $articleId
        ]);

        if (!$stmt->fetch()) {
            return $slug;
        }

        $counter++;
        $slug = $originalSlug . '-' . $counter;
    }
}

function formatBytes(int $bytes): string
{
    if ($bytes <= 0) {
        return '0 B';
    }

    $units = ['B', 'KB', 'MB', 'GB'];

    $power = floor(log($bytes, 1024));
    $power = min($power, count($units) - 1);

    return round($bytes / pow(1024, $power), 2) . ' ' . $units[$power];
}

/*
|--------------------------------------------------------------------------
| Récupération de l'article
|--------------------------------------------------------------------------
*/

$stmt = $db->prepare("
    SELECT *
    FROM articles
    WHERE id = :id
    LIMIT 1
");

$stmt->execute([
    ':id' => $id
]);

$article = $stmt->fetch();

if (!$article) {
    header('Location: index.php');
    exit;
}

/*
|--------------------------------------------------------------------------
| Catégories
|--------------------------------------------------------------------------
*/

$categoryStmt = $db->query("
    SELECT id, name
    FROM categories
    WHERE status = 'active'
    ORDER BY name ASC
");

$categories = $categoryStmt->fetchAll();

/*
|--------------------------------------------------------------------------
| Tags
|--------------------------------------------------------------------------
*/

$tagStmt = $db->query("
    SELECT id, name
    FROM tags
    ORDER BY name ASC
");

$tags = $tagStmt->fetchAll();

/*
|--------------------------------------------------------------------------
| Tags associés à l'article
|--------------------------------------------------------------------------
*/

$articleTagStmt = $db->prepare("
    SELECT tag_id
    FROM article_tags
    WHERE article_id = :article_id
");

$articleTagStmt->execute([
    ':article_id' => $id
]);

$selectedTags = array_map(
    'intval',
    $articleTagStmt->fetchAll(PDO::FETCH_COLUMN)
);

/*
|--------------------------------------------------------------------------
| Médiathèque
|--------------------------------------------------------------------------
*/

$mediaStmt = $db->query("
    SELECT
        id,
        original_name,
        file_path,
        mime_type,
        file_size,
        alt_text,
        caption,
        created_at
    FROM media
    WHERE mime_type LIKE 'image/%'
    ORDER BY created_at DESC
");

$mediaItems = $mediaStmt->fetchAll();

/*
|--------------------------------------------------------------------------
| POST
|--------------------------------------------------------------------------
*/

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $title = trim($_POST['title'] ?? '');
    $excerpt = trim($_POST['excerpt'] ?? '');
    $content = trim($_POST['content'] ?? '');

    $categoryId = !empty($_POST['category_id'])
        ? (int) $_POST['category_id']
        : null;

    $status = $_POST['status'] ?? 'draft';

    $featured = isset($_POST['featured']) ? 1 : 0;

    $selectedTags = isset($_POST['tags']) && is_array($_POST['tags'])
        ? array_map('intval', $_POST['tags'])
        : [];

    $selectedMediaId = !empty($_POST['featured_media_id'])
        ? (int) $_POST['featured_media_id']
        : null;

    $metaTitle = trim($_POST['meta_title'] ?? '');
    $metaDescription = trim($_POST['meta_description'] ?? '');
    $metaKeywords = trim($_POST['meta_keywords'] ?? '');

    $scheduledAt = !empty($_POST['scheduled_at'])
        ? trim($_POST['scheduled_at'])
        : null;

    /*
    |--------------------------------------------------------------------------
    | Validation
    |--------------------------------------------------------------------------
    */

    if ($title === '') {
        $error = 'Le titre de l’article est obligatoire.';
    } elseif ($content === '') {
        $error = 'Le contenu de l’article est obligatoire.';
    } elseif (
        !in_array(
            $status,
            ['draft', 'pending', 'published', 'scheduled', 'archived'],
            true
        )
    ) {
        $error = 'Le statut sélectionné est invalide.';
    }

    /*
    |--------------------------------------------------------------------------
    | Gestion du statut programmé
    |--------------------------------------------------------------------------
    */

    if (
        !$error &&
        $status === 'scheduled' &&
        empty($scheduledAt)
    ) {
        $error = 'Veuillez définir une date et une heure de publication.';
    }

    /*
    |--------------------------------------------------------------------------
    | Slug
    |--------------------------------------------------------------------------
    */

    if (!$error) {

        $requestedSlug = trim($_POST['slug'] ?? '');

        if ($requestedSlug !== '') {
            $slug = generateArticleSlug($requestedSlug);
        } else {
            $slug = generateArticleSlug($title);
        }

        $slug = uniqueArticleSlug(
            $db,
            $slug,
            $id
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Image
    |--------------------------------------------------------------------------
    */

    $featuredImage = $article['featured_image'] ?? null;

    /*
    | Si une nouvelle image est envoyée,
    | elle devient prioritaire sur la médiathèque.
    */

    if (
        !$error &&
        isset($_FILES['featured_image']) &&
        $_FILES['featured_image']['error'] !== UPLOAD_ERR_NO_FILE
    ) {

        $file = $_FILES['featured_image'];

        if ($file['error'] !== UPLOAD_ERR_OK) {
            $error = 'Une erreur est survenue lors de l’envoi de l’image.';
        } elseif ($file['size'] > 5 * 1024 * 1024) {
            $error = 'L’image ne doit pas dépasser 5 Mo.';
        } else {

            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mimeType = $finfo->file($file['tmp_name']);

            $allowedMimeTypes = [
                'image/jpeg' => 'jpg',
                'image/png'  => 'png',
                'image/webp' => 'webp',
                'image/gif'  => 'gif'
            ];

            if (!isset($allowedMimeTypes[$mimeType])) {

                $error = 'Format d’image non autorisé.';

            } else {

                $uploadDirectory = __DIR__ . '/../../public/uploads/articles/';

                if (!is_dir($uploadDirectory)) {
                    mkdir($uploadDirectory, 0755, true);
                }

                $filename =
                    bin2hex(random_bytes(16))
                    . '.'
                    . $allowedMimeTypes[$mimeType];

                $destination = $uploadDirectory . $filename;

                if (!move_uploaded_file($file['tmp_name'], $destination)) {

                    $error = 'Impossible d’enregistrer la nouvelle image.';

                } else {

                    /*
                     * On conserve seulement le nom du fichier
                     * pour rester compatible avec les pages publiques
                     * existantes.
                     */
                    $featuredImage = $filename;

                    /*
                     * Une nouvelle image remplace
                     * la sélection de la médiathèque.
                     */
                    $selectedMediaId = null;
                }
            }
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Vérification de la médiathèque
    |--------------------------------------------------------------------------
    */

    if (
        !$error &&
        $selectedMediaId !== null
    ) {

        $mediaCheck = $db->prepare("
            SELECT id
            FROM media
            WHERE id = :id
            AND mime_type LIKE 'image/%'
            LIMIT 1
        ");

        $mediaCheck->execute([
            ':id' => $selectedMediaId
        ]);

        if (!$mediaCheck->fetch()) {
            $error = 'L’image sélectionnée dans la médiathèque est invalide.';
            $selectedMediaId = null;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Publication
    |--------------------------------------------------------------------------
    */

    if (!$error) {

        $publishedAt = $article['published_at'];
        $finalScheduledAt = null;

        if ($status === 'published') {

            if (empty($publishedAt)) {
                $publishedAt = date('Y-m-d H:i:s');
            }

        } elseif ($status === 'scheduled') {

            $finalScheduledAt = $scheduledAt;

            $publishedAt = null;

        } else {

            $publishedAt = null;
        }

        /*
        |--------------------------------------------------------------------------
        | Transaction
        |--------------------------------------------------------------------------
        */

        try {

            $db->beginTransaction();

            /*
            | Si une image de la médiathèque est sélectionnée,
            | on conserve l'ancienne image physique éventuelle,
            | mais featured_media_id devient prioritaire.
            */

            if ($selectedMediaId !== null) {

                /*
                 * On conserve featured_image pour compatibilité.
                 */
                $featuredImageToSave = $featuredImage;

            } else {

                $featuredImageToSave = $featuredImage;
            }

            /*
            |--------------------------------------------------------------------------
            | Mise à jour article
            |--------------------------------------------------------------------------
            */

            $update = $db->prepare("
                UPDATE articles
                SET
                    category_id = :category_id,
                    title = :title,
                    slug = :slug,
                    excerpt = :excerpt,
                    content = :content,
                    featured_image = :featured_image,
                    featured_media_id = :featured_media_id,
                    status = :status,
                    featured = :featured,
                    published_at = :published_at,
                    scheduled_at = :scheduled_at,
                    meta_title = :meta_title,
                    meta_description = :meta_description,
                    meta_keywords = :meta_keywords
                WHERE id = :id
            ");

            $update->execute([
                ':category_id' => $categoryId,
                ':title' => $title,
                ':slug' => $slug,
                ':excerpt' => $excerpt,
                ':content' => $content,
                ':featured_image' => $featuredImageToSave,
                ':featured_media_id' => $selectedMediaId,
                ':status' => $status,
                ':featured' => $featured,
                ':published_at' => $publishedAt,
                ':scheduled_at' => $finalScheduledAt,
                ':meta_title' => $metaTitle !== '' ? $metaTitle : null,
                ':meta_description' => $metaDescription !== '' ? $metaDescription : null,
                ':meta_keywords' => $metaKeywords !== '' ? $metaKeywords : null,
                ':id' => $id
            ]);

            /*
            |--------------------------------------------------------------------------
            | Mise à jour des tags
            |--------------------------------------------------------------------------
            */

            $deleteTags = $db->prepare("
                DELETE FROM article_tags
                WHERE article_id = :article_id
            ");

            $deleteTags->execute([
                ':article_id' => $id
            ]);

            if (!empty($selectedTags)) {

                $insertTag = $db->prepare("
                    INSERT INTO article_tags
                    (
                        article_id,
                        tag_id
                    )
                    VALUES
                    (
                        :article_id,
                        :tag_id
                    )
                ");

                foreach ($selectedTags as $tagId) {

                    $insertTag->execute([
                        ':article_id' => $id,
                        ':tag_id' => $tagId
                    ]);
                }
            }

            $db->commit();

            header(
                'Location: edit.php?id='
                . $id
                . '&updated=1'
            );

            exit;

        } catch (Throwable $e) {

            if ($db->inTransaction()) {
                $db->rollBack();
            }

            $error = 'Impossible de modifier l’article.';

            /*
             * Si une nouvelle image vient d'être uploadée
             * mais que la transaction échoue, on peut supprimer
             * cette nouvelle image.
             */
        }
    }
}

/*
|--------------------------------------------------------------------------
| Image sélectionnée actuellement
|--------------------------------------------------------------------------
*/

$currentMediaId = !empty($article['featured_media_id'])
    ? (int) $article['featured_media_id']
    : null;

$currentMedia = null;

if ($currentMediaId) {

    $currentMediaStmt = $db->prepare("
        SELECT *
        FROM media
        WHERE id = :id
        LIMIT 1
    ");

    $currentMediaStmt->execute([
        ':id' => $currentMediaId
    ]);

    $currentMedia = $currentMediaStmt->fetch();
}

/*
|--------------------------------------------------------------------------
| Image actuelle pour aperçu
|--------------------------------------------------------------------------
*/

$currentImageUrl = null;

if ($currentMedia && !empty($currentMedia['file_path'])) {

    $currentImageUrl =
        BASE_URL
        . '/public/'
        . ltrim($currentMedia['file_path'], '/');

} elseif (!empty($article['featured_image'])) {

    $currentImageUrl =
        BASE_URL
        . '/public/uploads/articles/'
        . rawurlencode($article['featured_image']);
}

?>
<!DOCTYPE html>
<html lang="fr">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Modifier l'article - <?= htmlspecialchars(APP_NAME) ?></title>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">

    <link href="https://cdn.quilljs.com/2.0.2/quill.snow.css" rel="stylesheet">

    <style>
    body {
        background: #f5f7fb;
    }

    .page-header {
        background: #ffffff;
        border-bottom: 1px solid #e5e7eb;
        padding: 20px 0;
        margin-bottom: 25px;
    }

    .editor-card,
    .sidebar-card {
        background: #ffffff;
        border: 0;
        border-radius: 14px;
        box-shadow: 0 4px 20px rgba(0, 0, 0, .05);
    }

    .editor-card {
        padding: 25px;
    }

    .sidebar-card {
        padding: 20px;
        margin-bottom: 20px;
    }

    #editor {
        min-height: 450px;
    }

    .ql-editor {
        min-height: 450px;
        font-size: 16px;
        line-height: 1.7;
    }

    .media-item {
        cursor: pointer;
        border: 2px solid transparent;
        transition: .2s;
    }

    .media-item:hover {
        transform: translateY(-2px);
        box-shadow: 0 5px 15px rgba(0, 0, 0, .08);
    }

    .media-item.selected {
        border-color: #0d6efd;
    }

    .media-image {
        width: 100%;
        height: 140px;
        object-fit: cover;
        border-radius: 8px;
    }

    .current-image {
        width: 100%;
        max-height: 250px;
        object-fit: cover;
        border-radius: 10px;
    }

    .image-preview {
        display: none;
        margin-top: 15px;
    }

    .image-preview img {
        width: 100%;
        max-height: 250px;
        object-fit: cover;
        border-radius: 10px;
    }

    .sticky-sidebar {
        position: sticky;
        top: 20px;
    }
    </style>

</head>

<body>

    <div class="page-header">

        <div class="container-fluid px-4">

            <div class="d-flex justify-content-between align-items-center">

                <div>

                    <h1 class="h3 mb-1">

                        <i class="bi bi-pencil-square"></i>

                        Modifier l'article

                    </h1>

                    <p class="text-muted mb-0">

                        Modifiez le contenu et les paramètres de votre article.

                    </p>

                </div>

                <div>

                    <a href="index.php" class="btn btn-outline-secondary">

                        <i class="bi bi-arrow-left"></i>

                        Retour

                    </a>

                    <a href="preview.php?id=<?= $id ?>" target="_blank" class="btn btn-outline-primary">

                        <i class="bi bi-eye"></i>

                        Aperçu

                    </a>

                </div>

            </div>

        </div>

    </div>


    <div class="container-fluid px-4">

        <?php if (isset($_GET['updated'])): ?>

        <div class="alert alert-success">

            <i class="bi bi-check-circle"></i>

            Article modifié avec succès.

        </div>

        <?php endif; ?>


        <?php if ($error): ?>

        <div class="alert alert-danger">

            <i class="bi bi-exclamation-triangle"></i>

            <?= htmlspecialchars($error) ?>

        </div>

        <?php endif; ?>


        <form method="POST" enctype="multipart/form-data" id="articleForm">

            <div class="row">

                <!-- CONTENU PRINCIPAL -->

                <div class="col-lg-8">

                    <div class="editor-card">

                        <div class="mb-4">

                            <label for="title" class="form-label fw-bold">
                                Titre de l'article *
                            </label>

                            <input type="text" class="form-control form-control-lg" id="title" name="title"
                                value="<?= htmlspecialchars($_POST['title'] ?? $article['title']) ?>"
                                placeholder="Titre de votre article" required>

                        </div>


                        <div class="mb-4">

                            <label for="slug" class="form-label fw-bold">
                                Slug
                            </label>

                            <input type="text" class="form-control" id="slug" name="slug"
                                value="<?= htmlspecialchars($_POST['slug'] ?? $article['slug']) ?>"
                                placeholder="mon-article">

                            <small class="text-muted">

                                Laisser vide pour générer automatiquement à partir du titre.

                            </small>

                        </div>


                        <div class="mb-4">

                            <label for="excerpt" class="form-label fw-bold">
                                Extrait
                            </label>

                            <textarea class="form-control" id="excerpt" name="excerpt" rows="4"
                                placeholder="Courte présentation de l'article..."><?= htmlspecialchars($_POST['excerpt'] ?? $article['excerpt'] ?? '') ?></textarea>

                        </div>


                        <div class="mb-2">

                            <label class="form-label fw-bold">

                                Contenu *

                            </label>

                        </div>


                        <div id="editor"></div>

                        <textarea name="content" id="content"
                            hidden><?= htmlspecialchars($_POST['content'] ?? $article['content']) ?></textarea>


                        <!-- SEO -->

                        <hr class="my-5">

                        <h5 class="mb-3">

                            <i class="bi bi-search"></i>

                            Référencement SEO

                        </h5>


                        <div class="mb-3">

                            <label for="meta_title" class="form-label">
                                Meta titre
                            </label>

                            <input type="text" class="form-control" id="meta_title" name="meta_title" maxlength="255"
                                value="<?= htmlspecialchars($_POST['meta_title'] ?? $article['meta_title'] ?? '') ?>">

                        </div>


                        <div class="mb-3">

                            <label for="meta_description" class="form-label">
                                Meta description
                            </label>

                            <textarea class="form-control" id="meta_description" name="meta_description" rows="3"
                                maxlength="500"><?= htmlspecialchars($_POST['meta_description'] ?? $article['meta_description'] ?? '') ?></textarea>

                        </div>


                        <div class="mb-3">

                            <label for="meta_keywords" class="form-label">
                                Mots-clés
                            </label>

                            <input type="text" class="form-control" id="meta_keywords" name="meta_keywords"
                                value="<?= htmlspecialchars($_POST['meta_keywords'] ?? $article['meta_keywords'] ?? '') ?>"
                                placeholder="actualité, Côte d'Ivoire, économie">

                        </div>

                    </div>

                </div>


                <!-- SIDEBAR -->

                <div class="col-lg-4">

                    <div class="sticky-sidebar">

                        <!-- PUBLICATION -->

                        <div class="sidebar-card">

                            <h5 class="mb-3">

                                <i class="bi bi-send"></i>

                                Publication

                            </h5>


                            <div class="mb-3">

                                <label for="status" class="form-label">
                                    Statut
                                </label>

                                <select class="form-select" id="status" name="status">

                                    <?php
                                $currentStatus =
                                    $_POST['status']
                                    ?? $article['status'];
                                ?>

                                    <option value="draft" <?= $currentStatus === 'draft' ? 'selected' : '' ?>>
                                        Brouillon
                                    </option>

                                    <option value="pending" <?= $currentStatus === 'pending' ? 'selected' : '' ?>>
                                        En attente
                                    </option>

                                    <option value="published" <?= $currentStatus === 'published' ? 'selected' : '' ?>>
                                        Publié
                                    </option>

                                    <option value="scheduled" <?= $currentStatus === 'scheduled' ? 'selected' : '' ?>>
                                        Programmé
                                    </option>

                                    <option value="archived" <?= $currentStatus === 'archived' ? 'selected' : '' ?>>
                                        Archivé
                                    </option>

                                </select>

                            </div>


                            <div class="mb-3" id="scheduledContainer"
                                style="<?= $currentStatus === 'scheduled' ? '' : 'display:none;' ?>">

                                <label for="scheduled_at" class="form-label">
                                    Date de publication
                                </label>

                                <input type="datetime-local" class="form-control" id="scheduled_at" name="scheduled_at"
                                    value="<?= htmlspecialchars(
                                    $_POST['scheduled_at']
                                    ?? (
                                        !empty($article['scheduled_at'])
                                            ? date('Y-m-d\TH:i', strtotime($article['scheduled_at']))
                                            : ''
                                    )
                                ) ?>">

                            </div>


                            <div class="form-check mb-3">

                                <input class="form-check-input" type="checkbox" id="featured" name="featured" <?= (
                                    isset($_POST['featured'])
                                    || (!isset($_POST['featured']) && $article['featured'])
                                ) ? 'checked' : '' ?>>

                                <label class="form-check-label" for="featured">

                                    Mettre à la une

                                </label>

                            </div>


                            <button type="submit" class="btn btn-primary w-100">

                                <i class="bi bi-check-lg"></i>

                                Enregistrer les modifications

                            </button>

                        </div>


                        <!-- CATÉGORIE -->

                        <div class="sidebar-card">

                            <h5 class="mb-3">

                                <i class="bi bi-folder"></i>

                                Catégorie

                            </h5>


                            <select class="form-select" name="category_id">

                                <option value="">
                                    Sans catégorie
                                </option>

                                <?php
                            $selectedCategory =
                                $_POST['category_id']
                                ?? $article['category_id'];
                            ?>

                                <?php foreach ($categories as $category): ?>

                                <option value="<?= $category['id'] ?>"
                                    <?= (int)$selectedCategory === (int)$category['id'] ? 'selected' : '' ?>>

                                    <?= htmlspecialchars($category['name']) ?>

                                </option>

                                <?php endforeach; ?>

                            </select>

                        </div>


                        <!-- TAGS -->

                        <div class="sidebar-card">

                            <h5 class="mb-3">

                                <i class="bi bi-tags"></i>

                                Tags

                            </h5>


                            <select class="form-select" name="tags[]" multiple size="7">

                                <?php foreach ($tags as $tag): ?>

                                <option value="<?= $tag['id'] ?>" <?= in_array(
                                        (int)$tag['id'],
                                        $selectedTags,
                                        true
                                    ) ? 'selected' : '' ?>>

                                    <?= htmlspecialchars($tag['name']) ?>

                                </option>

                                <?php endforeach; ?>

                            </select>

                            <small class="text-muted">

                                Maintenez Ctrl pour sélectionner plusieurs tags.

                            </small>

                        </div>


                        <!-- IMAGE -->

                        <div class="sidebar-card">

                            <h5 class="mb-3">

                                <i class="bi bi-image"></i>

                                Image à la une

                            </h5>


                            <?php if ($currentImageUrl): ?>

                            <div class="mb-3">

                                <img src="<?= htmlspecialchars($currentImageUrl) ?>" class="current-image"
                                    id="currentImage" alt="Image actuelle">

                            </div>

                            <?php endif; ?>


                            <input type="hidden" name="featured_media_id" id="featured_media_id"
                                value="<?= $currentMediaId ?: '' ?>">


                            <button type="button" class="btn btn-outline-primary w-100 mb-2" data-bs-toggle="modal"
                                data-bs-target="#mediaModal">

                                <i class="bi bi-collection"></i>

                                Choisir dans la médiathèque

                            </button>


                            <div class="text-center text-muted my-2">

                                ou

                            </div>


                            <label for="featured_image" class="form-label">

                                Importer une nouvelle image

                            </label>


                            <input type="file" class="form-control" id="featured_image" name="featured_image"
                                accept="image/jpeg,image/png,image/webp,image/gif">


                            <small class="text-muted d-block mt-2">

                                JPG, PNG, WEBP ou GIF — maximum 5 Mo.

                            </small>


                            <div class="image-preview" id="imagePreview">

                                <img src="" id="previewImage" alt="Aperçu">

                            </div>

                        </div>

                    </div>

                </div>

            </div>

        </form>

    </div>


    <!-- MODAL MÉDIATHÈQUE -->

    <div class="modal fade" id="mediaModal" tabindex="-1" aria-hidden="true">

        <div class="modal-dialog modal-xl modal-dialog-scrollable">

            <div class="modal-content">

                <div class="modal-header">

                    <h5 class="modal-title">

                        <i class="bi bi-images"></i>

                        Choisir une image

                    </h5>

                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>

                </div>


                <div class="modal-body">

                    <?php if (empty($mediaItems)): ?>

                    <div class="alert alert-info">

                        <i class="bi bi-info-circle"></i>

                        Aucune image disponible dans la médiathèque.

                        <a href="../media/upload.php" target="_blank">
                            Ajouter une image
                        </a>

                    </div>

                    <?php else: ?>

                    <div class="row g-3">

                        <?php foreach ($mediaItems as $media): ?>

                        <?php

                            $mediaUrl =
                                BASE_URL
                                . '/public/'
                                . ltrim($media['file_path'], '/');

                            $isSelected =
                                $currentMediaId
                                && (int)$currentMediaId === (int)$media['id'];

                            ?>

                        <div class="col-6 col-md-4 col-lg-3">

                            <div class="card media-item h-100 <?= $isSelected ? 'selected' : '' ?>"
                                data-media-id="<?= $media['id'] ?>" data-media-url="<?= htmlspecialchars($mediaUrl) ?>"
                                data-media-name="<?= htmlspecialchars($media['original_name'] ?? '') ?>">

                                <div class="card-body p-2">

                                    <img src="<?= htmlspecialchars($mediaUrl) ?>" class="media-image"
                                        alt="<?= htmlspecialchars($media['alt_text'] ?? '') ?>">

                                    <div class="mt-2">

                                        <div class="small fw-semibold text-truncate"
                                            title="<?= htmlspecialchars($media['original_name'] ?? '') ?>">

                                            <?= htmlspecialchars(
                                                    $media['original_name']
                                                    ?: 'Image'
                                                ) ?>

                                        </div>

                                        <small class="text-muted">

                                            <?= formatBytes(
                                                    (int)$media['file_size']
                                                ) ?>

                                        </small>

                                    </div>

                                </div>

                            </div>

                        </div>

                        <?php endforeach; ?>

                    </div>

                    <?php endif; ?>

                </div>


                <div class="modal-footer">

                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">

                        Annuler

                    </button>

                    <button type="button" class="btn btn-primary" id="selectMediaBtn" disabled>

                        <i class="bi bi-check-lg"></i>

                        Utiliser cette image

                    </button>

                </div>

            </div>

        </div>

    </div>


    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

    <script src="https://cdn.quilljs.com/2.0.2/quill.js"></script>


    <script>
    document.addEventListener('DOMContentLoaded', function() {

        /*
        |--------------------------------------------------------------------------
        | QUILL
        |--------------------------------------------------------------------------
        */

        const contentField =
            document.getElementById('content');

        const quill =
            new Quill('#editor', {

                theme: 'snow',

                modules: {

                    toolbar: [

                        [{
                            header: [1, 2, 3, false]
                        }],

                        ['bold', 'italic', 'underline', 'strike'],

                        [{
                            color: []
                        }, {
                            background: []
                        }],

                        [{
                            list: 'ordered'
                        }, {
                            list: 'bullet'
                        }],

                        [{
                            align: []
                        }],

                        ['blockquote', 'link'],

                        ['clean']

                    ]

                }

            });


        /*
        | Charger le contenu existant
        */

        const existingContent =
            contentField.value;

        if (existingContent.trim() !== '') {

            quill.root.innerHTML =
                existingContent;

        }


        /*
        | Avant l'envoi du formulaire,
        | récupérer le HTML de Quill.
        */

        document
            .getElementById('articleForm')
            .addEventListener('submit', function() {

                contentField.value =
                    quill.root.innerHTML;

            });


        /*
        |--------------------------------------------------------------------------
        | STATUT / PROGRAMMATION
        |--------------------------------------------------------------------------
        */

        const status =
            document.getElementById('status');

        const scheduledContainer =
            document.getElementById('scheduledContainer');

        function updateScheduledVisibility() {

            if (status.value === 'scheduled') {

                scheduledContainer.style.display =
                    'block';

            } else {

                scheduledContainer.style.display =
                    'none';

            }

        }

        status.addEventListener(
            'change',
            updateScheduledVisibility
        );

        updateScheduledVisibility();


        /*
        |--------------------------------------------------------------------------
        | APERÇU NOUVELLE IMAGE
        |--------------------------------------------------------------------------
        */

        const fileInput =
            document.getElementById('featured_image');

        const imagePreview =
            document.getElementById('imagePreview');

        const previewImage =
            document.getElementById('previewImage');

        const currentImage =
            document.getElementById('currentImage');


        fileInput.addEventListener(
            'change',
            function() {

                const file =
                    this.files[0];

                if (!file) {
                    return;
                }

                const reader =
                    new FileReader();

                reader.onload =
                    function(event) {

                        previewImage.src =
                            event.target.result;

                        imagePreview.style.display =
                            'block';

                        if (currentImage) {

                            currentImage.style.display =
                                'none';

                        }

                    };

                reader.readAsDataURL(file);


                /*
                | Une nouvelle image est prioritaire.
                | On désélectionne donc la médiathèque.
                */

                document
                    .getElementById('featured_media_id')
                    .value = '';

                document
                    .querySelectorAll('.media-item.selected')
                    .forEach(function(item) {

                        item.classList.remove('selected');

                    });

            }
        );


        /*
        |--------------------------------------------------------------------------
        | MÉDIATHÈQUE
        |--------------------------------------------------------------------------
        */

        let selectedMedia = null;

        const mediaItems =
            document.querySelectorAll('.media-item');

        const selectMediaBtn =
            document.getElementById('selectMediaBtn');

        const mediaInput =
            document.getElementById('featured_media_id');


        mediaItems.forEach(function(item) {

            item.addEventListener(
                'click',
                function() {

                    mediaItems.forEach(function(other) {

                        other.classList.remove(
                            'selected'
                        );

                    });

                    this.classList.add('selected');

                    selectedMedia = {

                        id: this.dataset.mediaId,

                        url: this.dataset.mediaUrl,

                        name: this.dataset.mediaName

                    };

                    selectMediaBtn.disabled =
                        false;

                }
            );

        });


        selectMediaBtn.addEventListener(
            'click',
            function() {

                if (!selectedMedia) {
                    return;
                }

                mediaInput.value =
                    selectedMedia.id;


                /*
                | Si une image de la médiathèque est choisie,
                | on annule l'upload local.
                */

                fileInput.value = '';

                imagePreview.style.display =
                    'none';


                if (currentImage) {

                    currentImage.src =
                        selectedMedia.url;

                    currentImage.style.display =
                        'block';

                } else {

                    /*
                    | Création dynamique de l'aperçu
                    */

                    const image =
                        document.createElement('img');

                    image.id =
                        'currentImage';

                    image.src =
                        selectedMedia.url;

                    image.className =
                        'current-image';

                    image.alt =
                        selectedMedia.name;

                    fileInput
                        .parentNode
                        .insertBefore(
                            image,
                            fileInput
                        );

                }


                /*
                | Fermer la fenêtre
                */

                const modalElement =
                    document.getElementById(
                        'mediaModal'
                    );

                const modal =
                    bootstrap.Modal.getInstance(
                        modalElement
                    );

                if (modal) {
                    modal.hide();
                }

            }
        );

    });
    </script>

</body>

</html>