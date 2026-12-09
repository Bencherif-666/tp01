```php
<?php
// pv/pv.php : Procès-Verbal Global par filière

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/fonctions.php';

$filieres = [
    'TC', '2SC', '3ISIL', '3SI', 'M1',
    'M2RSSI', 'M2WIC', 'M2ISI', '1ING', '2ING'
];

$selectedFiliere = trim((string)($_GET['filiere'] ?? $_POST['filiere'] ?? ''));

// Trois adresses email destinataires
$emailDestinataires = $_POST['email_destinataires'] ?? ['', '', ''];

if (!is_array($emailDestinataires)) {
    $emailDestinataires = ['', '', ''];
}

$emailDestinataires = array_slice($emailDestinataires, 0, 3);

$emailDestinataires = array_pad(
    array_map(
        fn($email) => trim((string)$email),
        $emailDestinataires
    ),
    3,
    ''
);

$messageEnvoi = '';
$typeMessageEnvoi = 'info';

if (!in_array($selectedFiliere, $filieres, true)) {
    $selectedFiliere = '';
}

$etudiantsPv = [];

$statsFiliere = [
    'moyenne' => null,
    'min'     => null,
    'max'     => null,
    'count'   => 0
];

// =====================================================
// 1. RÉCUPÉRATION DES ÉTUDIANTS ET CALCUL DES MOYENNES
// =====================================================

if ($selectedFiliere !== '') {

    $stmtEtudiants = $pdo->prepare("
        SELECT id, numero, nom_prenom, filiere
        FROM personne
        WHERE filiere = :filiere
        ORDER BY nom_prenom ASC
    ");

    $stmtEtudiants->execute([
        ':filiere' => $selectedFiliere
    ]);

    $listeEtudiants = $stmtEtudiants->fetchAll(PDO::FETCH_ASSOC);

    $moyennesValides = [];

    $stmtNotes = $pdo->prepare("
        SELECT n.note, m.coefficient
        FROM note n
        INNER JOIN module m ON m.id = n.module_id
        WHERE n.etudiant_id = :eid
    ");

    foreach ($listeEtudiants as $etudiant) {

        $stmtNotes->execute([
            ':eid' => $etudiant['id']
        ]);

        $notes = $stmtNotes->fetchAll(PDO::FETCH_ASSOC);

        $sommePoints = 0;
        $sommeCoeffs = 0;

        foreach ($notes as $n) {

            $coefficient = (float)$n['coefficient'];
            $note = (float)$n['note'];

            $sommePoints += $note * $coefficient;
            $sommeCoeffs += $coefficient;
        }

        if ($sommeCoeffs > 0) {

            $moyenne = round($sommePoints / $sommeCoeffs, 2);

            $moyennesValides[] = $moyenne;

            $moyenneAffichee = number_format($moyenne, 2, '.', '');

        } else {

            $moyenne = null;
            $moyenneAffichee = '—';
        }

        $etudiantsPv[] = [
            'id'             => $etudiant['id'],
            'numero'         => $etudiant['numero'],
            'nom_prenom'     => $etudiant['nom_prenom'],
            'filiere'        => $etudiant['filiere'],
            'moyenne'        => $moyenne,
            'moyenne_format' => $moyenneAffichee,
            'nb_notes'       => count($notes)
        ];
    }

    // Statistiques de la filière

    if (count($moyennesValides) > 0) {

        $statsFiliere['count'] = count($moyennesValides);

        $statsFiliere['moyenne'] = round(
            array_sum($moyennesValides) / count($moyennesValides),
            2
        );

        $statsFiliere['min'] = min($moyennesValides);

        $statsFiliere['max'] = max($moyennesValides);
    }
}


// =====================================================
// 2. ENVOI DU PV GLOBAL AUX TROIS DESTINATAIRES
// =====================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['envoyer_pv'])) {

    if ($selectedFiliere === '') {

        $messageEnvoi = "Veuillez sélectionner une filière.";
        $typeMessageEnvoi = 'error';

    } elseif (
        count(array_filter(
            $emailDestinataires,
            fn($email) => filter_var($email, FILTER_VALIDATE_EMAIL)
        )) !== 3
    ) {

        $messageEnvoi = "Veuillez saisir trois adresses email valides.";
        $typeMessageEnvoi = 'error';

    } elseif (empty($etudiantsPv)) {

        $messageEnvoi = "Impossible d'envoyer le PV : aucun étudiant dans cette filière.";
        $typeMessageEnvoi = 'error';

    } else {

        try {

            // Vérifier Composer / PHPMailer

            $autoload = __DIR__ . '/../vendor/autoload.php';

            if (!file_exists($autoload)) {
                throw new RuntimeException(
                    "vendor/autoload.php introuvable. Vérifiez l'installation de Composer."
                );
            }

            require_once $autoload;

            // Charger la configuration SMTP

            $configMail = require __DIR__ . '/../config/mail.php';

            if (
                empty($configMail['smtp']['username']) ||
                empty($configMail['smtp']['password'])
            ) {
                throw new RuntimeException(
                    "Identifiants SMTP manquants dans config/mail.php."
                );
            }

            // Vérifier la cohérence de l'expéditeur

            if (
                strcasecmp(
                    $configMail['from_email'],
                    $configMail['smtp']['username']
                ) !== 0
            ) {
                throw new RuntimeException(
                    "L'adresse from_email doit correspondre au compte Gmail SMTP."
                );
            }

            // =================================================
            // CONFIGURATION PHPMailer
            // =================================================

            $mail = new PHPMailer\PHPMailer\PHPMailer(true);

            $mail->isSMTP();

            $mail->Host = $configMail['smtp']['host'];
            $mail->SMTPAuth = (bool)$configMail['smtp']['auth'];
            $mail->Username = $configMail['smtp']['username'];
            $mail->Password = $configMail['smtp']['password'];
            $mail->Port = (int)$configMail['smtp']['port'];
            $mail->Timeout = (int)$configMail['smtp']['timeout'];

            $mail->CharSet = 'UTF-8';
            $mail->Encoding = 'base64';

            $mail->SMTPAutoTLS = true;
            $mail->SMTPKeepAlive = false;

            // Configuration du chiffrement

            $encryption = strtolower(
                (string)$configMail['smtp']['encryption']
            );

            if ($encryption === 'tls') {

                $mail->SMTPSecure =
                    PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;

            } elseif ($encryption === 'ssl') {

                $mail->SMTPSecure =
                    PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;

            } else {

                throw new RuntimeException(
                    "Type de chiffrement SMTP invalide."
                );
            }

            // Diagnostic SMTP dans le journal PHP

            $mail->SMTPDebug = (int)$configMail['smtp']['debug'];
            $mail->Debugoutput = 'error_log';

            // Expéditeur

            $mail->setFrom(
                $configMail['from_email'],
                $configMail['from_name']
            );

            // Adresse de réponse

            if (!empty($configMail['reply_to'])) {
                $mail->addReplyTo($configMail['reply_to']);
            }

            // IMPORTANT :
            // Ne pas ajouter les trois destinataires ici.
            // Chaque adresse sera ajoutée individuellement
            // au moment de son propre envoi.

            // =================================================
            // CONSTRUCTION DU TABLEAU HTML
            // =================================================

            $filiereHTML = htmlspecialchars(
                $selectedFiliere,
                ENT_QUOTES | ENT_SUBSTITUTE,
                'UTF-8'
            );

            $tableauHTML = '';

            foreach ($etudiantsPv as $ligne) {

                $numero = htmlspecialchars(
                    (string)$ligne['numero'],
                    ENT_QUOTES | ENT_SUBSTITUTE,
                    'UTF-8'
                );

                $nom = htmlspecialchars(
                    (string)$ligne['nom_prenom'],
                    ENT_QUOTES | ENT_SUBSTITUTE,
                    'UTF-8'
                );

                $moyenne = htmlspecialchars(
                    (string)$ligne['moyenne_format'],
                    ENT_QUOTES | ENT_SUBSTITUTE,
                    'UTF-8'
                );

                if ($ligne['moyenne'] === null) {
                    $statut = 'Non calculée';
                } elseif ($ligne['moyenne'] >= 10) {
                    $statut = 'Admis';
                } else {
                    $statut = 'Ajourné';
                }

                $tableauHTML .= '
                    <tr>
                        <td style="border:1px solid #ccc;padding:10px;text-align:center;">
                            ' . $numero . '
                        </td>

                        <td style="border:1px solid #ccc;padding:10px;">
                            ' . $nom . '
                        </td>

                        <td style="border:1px solid #ccc;padding:10px;text-align:center;">
                            ' . $moyenne . '
                        </td>

                        <td style="border:1px solid #ccc;padding:10px;text-align:center;">
                            ' . $statut . '
                        </td>
                    </tr>
                ';
            }

            // =================================================
            // STATISTIQUES
            // =================================================

            $moyenneFiliere = $statsFiliere['moyenne'] !== null
                ? number_format($statsFiliere['moyenne'], 2, '.', '')
                : '—';

            $moyenneMin = $statsFiliere['min'] !== null
                ? number_format($statsFiliere['min'], 2, '.', '')
                : '—';

            $moyenneMax = $statsFiliere['max'] !== null
                ? number_format($statsFiliere['max'], 2, '.', '')
                : '—';

            // =================================================
            // MESSAGE EMAIL HTML
            // =================================================

            $mail->isHTML(true);

            $mail->Subject =
                'PV GLOBAL - Filiere ' .
                $selectedFiliere .
                ' - Annee universitaire 2026/2027';

            $mail->Body = '
            <!DOCTYPE html>
            <html lang="fr">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <title>PV Global</title>
            </head>

            <body style="
                font-family:Arial,sans-serif;
                background:#f4f4f4;
                padding:20px;
                color:#222;
            ">

                <div style="
                    max-width:900px;
                    margin:auto;
                    background:#fff;
                    padding:25px;
                    border:1px solid #ddd;
                ">

                    <div style="
                        text-align:center;
                        border-bottom:2px solid #222;
                        padding-bottom:15px;
                        line-height:1.8;
                    ">

                        <strong>République Algérienne Démocratique et Populaire</strong><br>

                        Ministère de l\'Enseignement Supérieur et de la Recherche Scientifique<br>

                        <strong>Université Djillali Liabes - Sidi Bel Abbès</strong><br>

                        Faculté des Sciences Exactes - Département d\'Informatique

                    </div>

                    <h2 style="text-align:center;margin-top:25px;">
                        PROCÈS-VERBAL GLOBAL
                    </h2>

                    <p style="text-align:center;line-height:1.8;">
                        Filière :
                        <strong>' . $filiereHTML . '</strong>
                        <br>
                        Année Universitaire 2026/2027
                    </p>

                    <table style="
                        width:100%;
                        border-collapse:collapse;
                        margin-top:20px;
                    ">

                        <thead>
                            <tr style="background:#eee;">

                                <th style="border:1px solid #ccc;padding:12px;">
                                    N° Étudiant
                                </th>

                                <th style="border:1px solid #ccc;padding:12px;">
                                    NOMS ET PRÉNOMS
                                </th>

                                <th style="border:1px solid #ccc;padding:12px;">
                                    MOY.GEN
                                </th>

                                <th style="border:1px solid #ccc;padding:12px;">
                                    RÉSULTAT
                                </th>

                            </tr>
                        </thead>

                        <tbody>
                            ' . $tableauHTML . '
                        </tbody>

                    </table>

                    <h3 style="margin-top:25px;">
                        Synthèse des résultats
                    </h3>

                    <table style="
                        width:100%;
                        border-collapse:collapse;
                        text-align:center;
                    ">

                        <tr style="background:#eee;">

                            <th style="border:1px solid #ccc;padding:12px;">
                                Moyenne
                            </th>

                            <th style="border:1px solid #ccc;padding:12px;">
                                Moy.Min
                            </th>

                            <th style="border:1px solid #ccc;padding:12px;">
                                Moy.Max
                            </th>

                        </tr>

                        <tr>

                            <td style="border:1px solid #ccc;padding:12px;">
                                ' . $moyenneFiliere . '
                            </td>

                            <td style="border:1px solid #ccc;padding:12px;">
                                ' . $moyenneMin . '
                            </td>

                            <td style="border:1px solid #ccc;padding:12px;">
                                ' . $moyenneMax . '
                            </td>

                        </tr>

                    </table>

                    <p style="
                        text-align:center;
                        color:#777;
                        font-size:12px;
                        margin-top:25px;
                    ">
                        Document généré automatiquement par le système de gestion des étudiants.
                    </p>

                </div>

            </body>
            </html>
            ';

            // =================================================
            // VERSION TEXTE
            // =================================================

            $mail->AltBody =
                "PV GLOBAL - Filière $selectedFiliere\n\n" .
                "Année universitaire 2026/2027\n\n" .
                "Moyenne : $moyenneFiliere\n" .
                "Moyenne minimale : $moyenneMin\n" .
                "Moyenne maximale : $moyenneMax\n\n" .
                "Nombre d'étudiants avec moyenne calculée : " .
                $statsFiliere['count'];

            // =================================================
            // ENVOI DE TROIS EMAILS SÉPARÉS
            // =================================================

            $emailsEnvoyes = 0;
            $erreursEnvoi = [];

            foreach ($emailDestinataires as $email) {

                try {

                    // Supprimer tous les anciens destinataires
                    $mail->clearAllRecipients();

                    // Ajouter uniquement le destinataire actuel
                    $mail->addAddress($email);

                    // Envoyer un email indépendant
                    $mail->send();

                    $emailsEnvoyes++;

                } catch (Throwable $e) {

                    $erreursEnvoi[] = $email . ' : ' . $e->getMessage();

                    error_log(
                        '[ERREUR ENVOI PV] ' .
                        $email .
                        ' : ' .
                        $e->getMessage()
                    );
                }
            }

            // =================================================
            // RÉSULTAT FINAL
            // =================================================

            if ($emailsEnvoyes === 3) {

                $messageEnvoi =
                    'Les trois emails ont été envoyés séparément avec succès !';

                $typeMessageEnvoi = 'success';

            } elseif ($emailsEnvoyes > 0) {

                $messageEnvoi =
                    $emailsEnvoyes .
                    '/3 emails envoyés. Certains envois ont échoué.';

                $typeMessageEnvoi = 'error';

            } else {

                $messageEnvoi =
                    'Échec de l’envoi des trois emails. Vérifiez les journaux PHP.';

                $typeMessageEnvoi = 'error';
            }

        } catch (Throwable $e) {

            error_log(
                '[ERREUR ENVOI PV] ' .
                get_class($e) .
                ' : ' .
                $e->getMessage()
            );

            $messageEnvoi =
                "ÉCHEC DE L'ENVOI : " .
                $e->getMessage();

            $typeMessageEnvoi = 'error';
        }
    }
}


// =====================================================
// 3. AFFICHAGE
// =====================================================

$base = '../';
$titre = 'PV';

require __DIR__ . '/../includes/header.php';

?>

<style>

.pv-controls {
    display:flex;
    justify-content:space-between;
    align-items:center;
    flex-wrap:wrap;
    gap:16px;
    margin-bottom:24px;
    background:var(--bg-subtle);
    padding:16px 20px;
    border-radius:var(--radius-lg);
    border:1px solid var(--border-light);
}

.pv-form-group {
    display:flex;
    align-items:center;
    gap:12px;
    flex-wrap:wrap;
}

.pv-form-group label {
    font-weight:600;
    color:var(--text-heading);
    font-size:14.5px;
}

.pv-form-group select,
.pv-form-group input {
    padding:9px 12px;
    font-size:14px;
    border:1px solid var(--border-medium);
    border-radius:var(--radius-md);
    background:#fff;
    color:#222;
    min-width:220px;
}

.pv-form-group button {
    padding:9px 16px;
    border:0;
    border-radius:8px;
    cursor:pointer;
    font-weight:600;
}

#zone-pv {
    background:#fff;
    border:1px solid var(--border-light);
    border-radius:var(--radius-lg);
    padding:30px;
    box-shadow:var(--shadow-sm);
    margin-top:10px;
}

.pv-entete-officiel {
    text-align:center;
    margin-bottom:25px;
    padding-bottom:18px;
    border-bottom:2px solid var(--border-light);
}

.pv-republique {
    font-size:13px;
    letter-spacing:.08em;
    font-weight:700;
    text-transform:uppercase;
    color:var(--text-muted);
}

.pv-institution {
    font-size:15px;
    font-weight:700;
    color:var(--text-heading);
    margin-top:4px;
}

.pv-faculte {
    font-size:13.5px;
    color:var(--text-body);
}

.pv-title-banner {
    display:flex;
    justify-content:space-between;
    align-items:center;
    flex-wrap:wrap;
    gap:12px;
    margin-bottom:20px;
}

.pv-title-banner h3 {
    margin:0;
    font-size:22px;
    color:var(--primary);
    text-transform:uppercase;
    letter-spacing:.05em;
    font-weight:800;
}

.pv-badge-filiere {
    background:var(--primary-light);
    color:var(--primary);
    border:1px solid var(--primary-light-border);
    padding:6px 14px;
    border-radius:var(--radius-full);
    font-size:13.5px;
}

table.pv-table {
    width:100%;
    margin-bottom:24px;
    border-collapse:separate;
    border-spacing:0;
}

table.pv-table th {
    background:var(--bg-alt);
    font-size:13px;
    text-transform:uppercase;
    padding:12px 14px;
    border-bottom:2px solid var(--border-medium);
}

table.pv-table td {
    padding:11px 14px;
    font-size:13.5px;
}

.pv-note-admis {
    color:#15803d;
    font-weight:700;
}

.pv-note-ajourne {
    color:#b91c1c;
    font-weight:700;
}

.pv-stats-container {
    background:var(--bg-subtle);
    border:1px solid var(--border-light);
    border-radius:var(--radius-md);
    padding:20px 24px;
    margin-top:20px;
}

.pv-stats-title {
    font-size:13.5px;
    font-weight:700;
    text-transform:uppercase;
    color:var(--text-muted);
    margin-bottom:14px;
}

.pv-stats-grid {
    display:grid;
    grid-template-columns:repeat(auto-fit,minmax(180px,1fr));
    gap:16px;
}

.pv-stat-card {
    background:#fff;
    border:1px solid var(--border-light);
    border-radius:var(--radius-md);
    padding:14px 18px;
    text-align:center;
    box-shadow:var(--shadow-sm);
}

.pv-stat-label {
    display:block;
    font-size:12.5px;
    font-weight:600;
    color:var(--text-muted);
    text-transform:uppercase;
    margin-bottom:6px;
}

.pv-stat-value {
    display:block;
    font-size:24px;
    font-weight:800;
    color:var(--text-heading);
}

.pv-stat-value.primary {color:var(--primary);}
.pv-stat-value.success {color:#15803d;}
.pv-stat-value.danger {color:#b91c1c;}

/* Formulaire des trois emails */

.pv-email-container {
    margin-top:25px;
    padding:22px;
    background:var(--bg-subtle);
    border:1px solid var(--border-light);
    border-radius:var(--radius-lg);
}

.pv-email-container h3 {
    margin:0 0 16px;
    color:var(--text-heading);
    font-size:17px;
}

.pv-email-grid {
    display:grid;
    grid-template-columns:repeat(3,minmax(0,1fr));
    gap:12px;
    margin-bottom:16px;
}

.pv-email-grid input {
    width:100%;
    box-sizing:border-box;
    padding:12px;
    border:1px solid var(--border-medium);
    border-radius:8px;
    background:#fff;
    color:#222;
    font-size:14px;
}

.pv-email-button {
    background:#2563eb;
    color:white;
    border:none;
    border-radius:8px;
    padding:12px 24px;
    font-weight:700;
    font-size:14px;
    cursor:pointer;
}

.pv-email-button:hover {
    background:#1d4ed8;
}

@media(max-width:700px) {

    #zone-pv {
        padding:12px;
        overflow-x:auto;
    }

    table.pv-table {
        min-width:550px;
    }

    .pv-controls {
        align-items:flex-start;
    }

    .pv-email-grid {
        grid-template-columns:1fr;
    }
}

@media print {

    @page {
        margin:1.5cm;
        size:A4 portrait;
    }

    body {
        background:#fff!important;
        color:#000!important;
        font-family:Arial,sans-serif!important;
        margin:0!important;
        padding:0!important;
    }

    #page > *:not(#zone-pv),
    #menu,
    .header-brand,
    .pv-controls,
    .pv-email-container,
    #pied,
    footer,
    hr,
    h2 {
        display:none!important;
    }

    #page {
        display:block!important;
        box-shadow:none!important;
        border:none!important;
        padding:0!important;
        margin:0!important;
        width:100%!important;
        max-width:100%!important;
    }

    #zone-pv {
        display:block!important;
        border:none!important;
        box-shadow:none!important;
        padding:0!important;
        margin:0!important;
        width:100%!important;
    }

    .pv-entete-officiel {
        border-bottom:2px solid #000!important;
    }

    .pv-title-banner h3 {
        color:#000!important;
    }

    .pv-badge-filiere {
        background:none!important;
        border:1px solid #000!important;
        color:#000!important;
    }

    table.pv-table {
        border:1px solid #000!important;
        width:100%!important;
        border-collapse:collapse!important;
    }

    table.pv-table th,
    table.pv-table td {
        border:1px solid #000!important;
        padding:8px!important;
        color:#000!important;
    }

    table.pv-table th {
        background:#eee!important;
    }

    .pv-stats-container {
        border:1px solid #000!important;
        background:#fafafa!important;
        page-break-inside:avoid;
    }

    .pv-stat-card {
        border:1px solid #666!important;
        box-shadow:none!important;
    }

    .pv-stat-value {
        color:#000!important;
    }
}

</style>


<!-- =================================================
     BARRE DE CONTRÔLE
================================================== -->

<div class="pv-controls">

    <form method="get" action="pv.php" class="pv-form-group" id="form-filiere">

        <label for="select-filiere">Filière :</label>

        <select
            name="filiere"
            id="select-filiere"
            onchange="this.form.submit()"
        >

            <option value="">— Choisir une filière —</option>

            <?php foreach ($filieres as $f): ?>

                <option
                    value="<?= h($f) ?>"
                    <?= $selectedFiliere === $f ? 'selected' : '' ?>
                >
                    <?= h($f) ?>
                </option>

            <?php endforeach; ?>

        </select>

        <button type="submit">Afficher</button>

    </form>


    <?php if ($selectedFiliere !== ''): ?>

        <button
            type="button"
            class="btn-print"
            onclick="window.print()"
            style="font-weight:600;padding:8px 18px;"
        >
            🖨️ Imprimer le PV
        </button>

    <?php endif; ?>

</div>


<!-- =================================================
     MESSAGE DE RÉSULTAT
================================================== -->

<?php if ($messageEnvoi !== ''): ?>

    <div
        role="status"
        style="
            padding:13px 16px;
            margin:12px 0 20px;
            border-radius:8px;
            border:1px solid <?= $typeMessageEnvoi === 'success' ? '#86c99a' : '#e3a0a0' ?>;
            background:<?= $typeMessageEnvoi === 'success' ? '#effaf1' : '#fff1f1' ?>;
            color:<?= $typeMessageEnvoi === 'success' ? '#166534' : '#991b1b' ?>;
            overflow-wrap:anywhere;
        "
    >

        <?= h($messageEnvoi) ?>

    </div>

<?php endif; ?>


<!-- =================================================
     CONTENU DU PV
================================================== -->

<?php if ($selectedFiliere === ''): ?>

    <div style="
        background:var(--bg-subtle);
        border:1px dashed var(--border-medium);
        border-radius:var(--radius-lg);
        padding:40px 20px;
        text-align:center;
        color:var(--text-muted);
        margin-top:10px;
    ">

        <h3 style="margin:0 0 8px;color:var(--text-heading);">
            Procès-Verbal Global (PV)
        </h3>

        <p>
            Veuillez sélectionner une filière pour afficher son PV Global
            et les statistiques associées.
        </p>

    </div>

<?php else: ?>

    <div id="zone-pv">

        <div class="pv-entete-officiel">

            <div class="pv-republique">
                République Algérienne Démocratique et Populaire
            </div>

            <div class="pv-institution">
                Ministère de l'Enseignement Supérieur et de la Recherche Scientifique
            </div>

            <div class="pv-institution">
                Université Djillali Liabes • Sidi Bel Abbès
            </div>

            <div class="pv-faculte">
                Faculté des Sciences Exactes • Département d'Informatique
            </div>

        </div>


        <div class="pv-title-banner">

            <h3>PV GLOBAL</h3>

            <span class="pv-badge-filiere">

                Filière :
                <strong><?= h($selectedFiliere) ?></strong>

                • Année Universitaire 2026/2027

            </span>

        </div>


        <?php if (empty($etudiantsPv)): ?>

            <p style="
                color:var(--text-muted);
                padding:20px 0;
                text-align:center;
            ">

                Aucun étudiant inscrit dans la filière
                <?= h($selectedFiliere) ?> pour le moment.

            </p>

        <?php else: ?>


            <table class="liste pv-table" id="table-pv">

                <thead>

                    <tr>

                        <th style="width:140px;text-align:center;">
                            N° Étudiant
                        </th>

                        <th>NOMS ET PRÉNOMS</th>

                        <th style="width:160px;text-align:center;">
                            MOY.GEN
                        </th>

                    </tr>

                </thead>


                <tbody>

                    <?php foreach ($etudiantsPv as $ligne): ?>

                        <tr>

                            <td style="text-align:center;font-weight:600;">

                                <?= h($ligne['numero']) ?>

                            </td>

                            <td>

                                <strong>
                                    <?= h($ligne['nom_prenom']) ?>
                                </strong>

                            </td>

                            <td style="text-align:center;">

                                <?php if ($ligne['moyenne'] !== null): ?>

                                    <span class="<?= $ligne['moyenne'] >= 10 ? 'pv-note-admis' : 'pv-note-ajourne' ?>">

                                        <?= h($ligne['moyenne_format']) ?>

                                    </span>

                                <?php else: ?>

                                    <span style="color:var(--text-muted);">
                                        —
                                    </span>

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                </tbody>

            </table>


            <!-- STATISTIQUES -->

            <div class="pv-stats-container">

                <div class="pv-stats-title">

                    Synthèse des résultats • Filière
                    <?= h($selectedFiliere) ?>

                </div>


                <div class="pv-stats-grid">

                    <div class="pv-stat-card">

                        <span class="pv-stat-label">
                            Moyenne
                        </span>

                        <span class="pv-stat-value primary">

                            <?= $statsFiliere['moyenne'] !== null
                                ? number_format($statsFiliere['moyenne'], 2, '.', '')
                                : '—'
                            ?>

                        </span>

                    </div>


                    <div class="pv-stat-card">

                        <span class="pv-stat-label">
                            Moy.Min
                        </span>

                        <span class="pv-stat-value danger">

                            <?= $statsFiliere['min'] !== null
                                ? number_format($statsFiliere['min'], 2, '.', '')
                                : '—'
                            ?>

                        </span>

                    </div>


                    <div class="pv-stat-card">

                        <span class="pv-stat-label">
                            Moy.Max
                        </span>

                        <span class="pv-stat-value success">

                            <?= $statsFiliere['max'] !== null
                                ? number_format($statsFiliere['max'], 2, '.', '')
                                : '—'
                            ?>

                        </span>

                    </div>

                </div>

            </div>

        <?php endif; ?>

    </div>


    <!-- =================================================
         4. FORMULAIRE EMAIL SOUS LE PV
    ================================================== -->

    <?php if (!empty($etudiantsPv)): ?>

        <form
            method="post"
            action="pv.php?filiere=<?= rawurlencode($selectedFiliere) ?>"
            class="pv-email-container"
        >

            <input
                type="hidden"
                name="filiere"
                value="<?= h($selectedFiliere) ?>"
            >

            <h3>
                📧 Envoyer le PV par email
            </h3>

            <div class="pv-email-grid">

                <?php for ($i = 0; $i < 3; $i++): ?>

                    <input
                        type="email"
                        name="email_destinataires[]"
                        value="<?= h($emailDestinataires[$i]) ?>"
                        placeholder="Email destinataire <?= $i + 1 ?>"
                        required
                    >

                <?php endfor; ?>

            </div>

            <button
                type="submit"
                name="envoyer_pv"
                value="1"
                class="pv-email-button"
            >
                📧 Envoyer le PV aux trois destinataires
            </button>

        </form>

    <?php endif; ?>

<?php endif; ?>


<script src="<?= $base ?>js/script.js"></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
```
