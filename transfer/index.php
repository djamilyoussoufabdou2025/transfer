<?php
session_start();

// ---------------------------
// Configuration des admins
// ---------------------------
// Pour ajouter un nouvel administrateur :
// 1) Copier une ligne du format 'username' => 'motdepasse',
// 2) Coller puis modifier 'username' et 'motdepasse'.
// Exemple : 'mamadou' => 'monpass123',
$admins = [
    'admin1'   => 'admin123',   // compte principal (existant)
    'djayouf' => 'passdjayouf',  // compte 2
    'djadja'   => 'passdjadja', // compte 3
    'user4'    => 'pass4user'   // compte 4
];
// ---------------------------

// Réinitialiser la réception si demandé
if (isset($_GET['reset_receive'])) {
    unset($_SESSION['received_transaction']);
    header("Location: ".str_replace('?reset_receive=1', '', $_SERVER['REQUEST_URI']));
    exit;
}

// Configuration de la base de données
$db_host = 'localhost';
$db_name = 'transfert_argent';
$db_user = 'root';
$db_pass = '';

try {
    $db = new PDO("mysql:host=$db_host;dbname=$db_name", $db_user, $db_pass);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch(PDOException $e) {
    die("Erreur de connexion: " . $e->getMessage());
}

// Fonction pour générer un code aléatoire
function generateRandomCode($length = 8) {
    $characters = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $code = '';
    for ($i = 0; $i < $length; $i++) {
        $code .= $characters[rand(0, strlen($characters) - 1)];
    }
    return $code;
}

// Fonction pour obtenir le taux de change
function getExchangeRate($db, $from_country, $to_country) {
    if ($from_country == $to_country) return 1;
    
    try {
        $stmt = $db->prepare("SELECT rate FROM exchange_rates 
                            WHERE from_country = ? AND to_country = ?");
        $stmt->execute([$from_country, $to_country]);
        $rate = $stmt->fetchColumn();
        
        return $rate ? $rate : 1;
    } catch(PDOException $e) {
        return 1;
    }
}

// Liste des pays avec leurs devises
$countries = [
    'France' => 'EUR',
    'Allemagne' => 'EUR',
    'Sénégal' => 'XOF',
    'Comores' => 'KMF',
    'USA' => 'USD',
    'UK' => 'GBP',
    'Espagne' => 'EUR',
    'Italie' => 'EUR',
    'Maroc' => 'MAD',
    'Tunisie' => 'TND',
    'Algérie' => 'DZD',
    'Côte d\'Ivoire' => 'XOF',
    'Belgique' => 'EUR',
    'Suisse' => 'CHF',
    'Canada' => 'CAD',
    'Inde' => 'INR',
    'Chine' => 'CNY',
    'Japon' => 'JPY',
    'Australie' => 'AUD',
    'Qatar' => 'QAR'
];

// Fonction pour obtenir le symbole monétaire
function getCurrencySymbol($currency_code) {
    $symbols = [
        'EUR' => '€',
        'XOF' => 'FCFA',
        'KMF' => 'KMF',
        'USD' => '$',
        'GBP' => '£',
        'MAD' => 'MAD',
        'TND' => 'TND',
        'DZD' => 'DZD',
        'CHF' => 'CHF',
        'CAD' => 'CA$',
        'INR' => '₹',
        'CNY' => '¥',
        'JPY' => '¥',
        'AUD' => 'A$',
        'QAR' => 'QR'
    ];
    return $symbols[$currency_code] ?? $currency_code;
}

// Fonction pour générer un QR code
function generateQRCode($text) {
    return "https://api.qrserver.com/v1/create-qr-code/?size=150x150&data=".urlencode($text);
}

// Traitement de la connexion admin (maintenant multi-admins)
if (isset($_POST['login'])) {
    $admin_user = isset($_POST['admin_user']) ? trim($_POST['admin_user']) : '';
    $password = isset($_POST['password']) ? trim($_POST['password']) : '';
    
    if ($admin_user === '' || $password === '') {
        $login_error = "Veuillez sélectionner un administrateur et entrer le mot de passe.";
    } else {
        // Vérifier si l'utilisateur existe dans la liste $admins
        if (array_key_exists($admin_user, $admins) && $admins[$admin_user] === $password) {
            $_SESSION['admin_logged'] = true;
            $_SESSION['admin_user'] = $admin_user;
        } else {
            $login_error = "Nom d'utilisateur ou mot de passe incorrect.";
        }
    }
}

// Déconnexion
if (isset($_GET['logout'])) {
    session_destroy();
    header("Location: ".$_SERVER['PHP_SELF']);
    exit;
}

// Traitement de l'envoi d'argent
if (isset($_POST['send_money'])) {
    $sender_name = htmlspecialchars($_POST['sender_name']);
    $sender_phone = htmlspecialchars($_POST['sender_phone']);
    $sender_country = $_POST['sender_country'];
    $receiver_name = htmlspecialchars($_POST['receiver_name']);
    $receiver_phone = htmlspecialchars($_POST['receiver_phone']);
    $receiver_country = $_POST['receiver_country'];
    $amount = floatval($_POST['amount']);
    
    // Calcul des frais (5% si même pays, 10% si pays différents)
    $fees_percentage = ($sender_country == $receiver_country) ? 0.05 : 0.10;
    $fees = $amount * $fees_percentage;
    $amount_after_fees = $amount - $fees;
    
    // Calcul du montant converti
    $rate = getExchangeRate($db, $sender_country, $receiver_country);
    $converted_amount = $amount_after_fees * $rate;
    
    // Génération d'un code unique
    $code = generateRandomCode();
    $code_exists = true;
    while ($code_exists) {
        $stmt = $db->prepare("SELECT COUNT(*) FROM transactions WHERE code = ?");
        $stmt->execute([$code]);
        $code_exists = $stmt->fetchColumn() > 0;
        if ($code_exists) {
            $code = generateRandomCode();
        }
    }
    
    try {
        $stmt = $db->prepare("INSERT INTO transactions 
                            (sender_name, sender_phone, sender_country, 
                             receiver_name, receiver_phone, receiver_country, 
                             amount, fees, converted_amount, code, created_at) 
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->execute([
            $sender_name, $sender_phone, $sender_country,
            $receiver_name, $receiver_phone, $receiver_country,
            $amount, $fees, $converted_amount, $code
        ]);
        
        $transaction_id = $db->lastInsertId();
        $stmt = $db->prepare("SELECT * FROM transactions WHERE id = ?");
        $stmt->execute([$transaction_id]);
        $_SESSION['last_transaction'] = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $_SESSION['send_success'] = true;
        
        header("Location: ".$_SERVER['PHP_SELF']);
        exit;
    } catch(PDOException $e) {
        $send_error = "Erreur: " . $e->getMessage();
    }
}

// Traitement de la réception d'argent
if (isset($_POST['receive_money'])) {
    $code = $_POST['code'];
    
    try {
        $stmt = $db->prepare("SELECT * FROM transactions WHERE code = ?");
        $stmt->execute([$code]);
        $transaction = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($transaction) {
            if ($transaction['is_used']) {
                $receive_error = "Ce code a déjà été utilisé le " . date('d/m/Y H:i', strtotime($transaction['used_at']));
            } else {
                $update_stmt = $db->prepare("UPDATE transactions SET is_used = TRUE, used_at = NOW() WHERE id = ?");
                $update_stmt->execute([$transaction['id']]);
                
                // Récupérer à nouveau la transaction pour avoir la date mise à jour
                $stmt = $db->prepare("SELECT * FROM transactions WHERE id = ?");
                $stmt->execute([$transaction['id']]);
                $_SESSION['received_transaction'] = $stmt->fetch(PDO::FETCH_ASSOC);
                
                $receive_success = "Transaction validée avec succès!";
            }
        } else {
            $receive_error = "Aucune transaction trouvée avec ce code";
        }
    } catch(PDOException $e) {
        $receive_error = "Erreur: " . $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Système de Transfert d'Argent</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary-color: #4361ee;
            --secondary-color: #3f37c9;
            --accent-color: #4895ef;
            --success-color: #4cc9f0;
            --danger-color: #f72585;
            --warning-color: #f8961e;
            --light-color: #f8f9fa;
            --dark-color: #212529;
            --gray-color: #6c757d;
            --white-color: #ffffff;
            --border-radius: 8px;
            --box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
            --transition: all 0.3s ease;
        }
        
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            font-family: 'Poppins', sans-serif;
            line-height: 1.6;
            color: var(--dark-color);
            background-color: #f5f7fa;
            margin: 0;
            padding: 0;
        }
        
        .container {
            max-width: 1000px;
            margin: 20px auto;
            background: var(--white-color);
            padding: 30px;
            border-radius: var(--border-radius);
            box-shadow: var(--box-shadow);
        }
        
        h1, h2, h3, h4 {
            color: var(--primary-color);
            margin-bottom: 20px;
            font-weight: 600;
        }
        
        h1 {
            font-size: 28px;
            border-bottom: 2px solid var(--primary-color);
            padding-bottom: 10px;
        }
        
        h2 {
            font-size: 24px;
            color: var(--secondary-color);
        }
        
        h3 {
            font-size: 20px;
            color: var(--accent-color);
        }
        
        .form-group {
            margin-bottom: 20px;
        }
        
        label {
            display: block;
            margin-bottom: 8px;
            font-weight: 500;
            color: var(--dark-color);
        }
        
        input[type="text"],
        input[type="password"],
        input[type="number"],
        input[type="tel"],
        select {
            width: 100%;
            padding: 12px 15px;
            border: 1px solid #ced4da;
            border-radius: var(--border-radius);
            font-size: 16px;
            transition: var(--transition);
        }
        
        input[type="text"]:focus,
        input[type="password"]:focus,
        input[type="number"]:focus,
        input[type="tel"]:focus,
        select:focus {
            border-color: var(--primary-color);
            outline: none;
            box-shadow: 0 0 0 3px rgba(67, 97, 238, 0.2);
        }
        
        .btn {
            display: inline-block;
            padding: 12px 24px;
            border: none;
            border-radius: var(--border-radius);
            font-size: 16px;
            font-weight: 500;
            text-align: center;
            text-decoration: none;
            cursor: pointer;
            transition: var(--transition);
            margin-right: 10px;
            margin-bottom: 10px;
        }
        
        .btn-primary {
            background-color: var(--primary-color);
            color: var(--white-color);
        }
        
        .btn-primary:hover {
            background-color: var(--secondary-color);
            transform: translateY(-2px);
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
        }
        
        .btn-secondary {
            background-color: var(--warning-color);
            color: var(--white-color);
        }
        
        .btn-secondary:hover {
            background-color: #e07e0e;
            transform: translateY(-2px);
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
        }
        
        .btn-success {
            background-color: var(--success-color);
            color: var(--white-color);
        }
        
        .btn-success:hover {
            background-color: #3ab7e0;
            transform: translateY(-2px);
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
        }
        
        .btn-danger {
            background-color: var(--danger-color);
            color: var(--white-color);
        }
        
        .btn-danger:hover {
            background-color: #e5177b;
            transform: translateY(-2px);
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
        }
        
        .btn-print {
            background-color: var(--gray-color);
            color: var(--white-color);
        }
        
        .btn-print:hover {
            background-color: #5a6268;
            transform: translateY(-2px);
            box-shadow: 0 4px 8px rgba(0, 0, 0, 0.1);
        }
        
        .error {
            color: var(--danger-color);
            background-color: #fdecea;
            padding: 12px;
            border-radius: var(--border-radius);
            margin-bottom: 20px;
            border-left: 4px solid var(--danger-color);
        }
        
        .success {
            color: #2e7d32;
            background-color: #edf7ed;
            padding: 12px;
            border-radius: var(--border-radius);
            margin-bottom: 20px;
            border-left: 4px solid #2e7d32;
        }
        
        .dashboard {
            display: none;
            animation: fadeIn 0.5s ease;
        }
        
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        
        .transaction-details {
            background: var(--light-color);
            padding: 25px;
            border-radius: var(--border-radius);
            margin-top: 30px;
            box-shadow: 0 2px 4px rgba(0, 0, 0, 0.05);
        }
        
        .transaction-details p {
            margin-bottom: 10px;
            font-size: 16px;
        }
        
        .transaction-details strong {
            color: var(--dark-color);
            font-weight: 500;
        }
        
        .nav {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 30px;
            padding-bottom: 15px;
            border-bottom: 1px solid #e9ecef;
        }
        
        .conversion-info {
            background: #e7f3fe;
            padding: 15px;
            border-radius: var(--border-radius);
            margin: 20px 0;
            border-left: 4px solid var(--accent-color);
        }
        
        .code-display {
            font-size: 28px;
            font-weight: bold;
            letter-spacing: 2px;
            padding: 20px;
            background: #f8f9fa;
            border: 2px dashed var(--primary-color);
            text-align: center;
            margin: 25px 0;
            border-radius: var(--border-radius);
            color: var(--primary-color);
        }
        
        .success-box {
            background: #e8f5e9;
            padding: 25px;
            border-radius: var(--border-radius);
            margin-bottom: 30px;
            border-left: 4px solid #2e7d32;
        }
        
        .fees-info {
            background: #fff3e0;
            padding: 15px;
            border-radius: var(--border-radius);
            margin: 20px 0;
            border-left: 4px solid var(--warning-color);
        }
        
        .actions {
            display: flex;
            gap: 15px;
            margin-bottom: 25px;
            flex-wrap: wrap;
        }
        
        .card {
            background: var(--white-color);
            border-radius: var(--border-radius);
            box-shadow: var(--box-shadow);
            padding: 20px;
            margin-bottom: 20px;
        }
        
        .receipt {
            background: white;
            padding: 30px;
            border-radius: var(--border-radius);
            box-shadow: 0 0 20px rgba(0, 0, 0, 0.1);
            max-width: 600px;
            margin: 20px auto;
        }
        
        .receipt-header {
            text-align: center;
            margin-bottom: 30px;
        }
        
        .receipt-header h2 {
            color: var(--primary-color);
            margin-bottom: 5px;
        }
        
        .receipt-details {
            margin-bottom: 30px;
        }
        
        .receipt-details div {
            display: flex;
            justify-content: space-between;
            margin-bottom: 10px;
            padding-bottom: 10px;
            border-bottom: 1px dashed #eee;
        }
        
        .receipt-qr {
            text-align: center;
            margin-top: 30px;
        }
        
        .no-print {
            display: block;
        }
        
        @media print {
            body * {
                visibility: hidden;
            }
            .receipt-print, .receipt-print * {
                visibility: visible;
            }
            .receipt-print {
                position: absolute;
                left: 0;
                top: 0;
                width: 100%;
                padding: 0;
                margin: 0;
            }
            .no-print {
                display: none;
            }
        }
        
        @media (max-width: 768px) {
            .container {
                padding: 20px;
                margin: 10px;
            }
            
            .actions {
                flex-direction: column;
                gap: 10px;
            }
            
            .btn {
                width: 100%;
                margin-right: 0;
            }
        }



        body {
            font-family: Arial, sans-serif;
            background-color: #f0f8f5; /* Couleur douce de fond */
            margin: 0;
            padding: 0;
        }

        header {
            background-color: #2e8b57; /* Vert Comores */
            color: white;
            padding: 20px;
            text-align: center;
        }

        nav {
            background-color: #3cb371;
            display: flex;
            justify-content: center;
            padding: 10px 0;
        }

        nav a {
            color: white;
            text-decoration: none;
            margin: 0 15px;
            font-weight: bold;
        }

        nav a:hover {
            text-decoration: underline;
        }

        main {
            padding: 20px;
        }

        .image-container {
            display: flex;
            flex-wrap: wrap;
            gap: 20px;
            justify-content: center;
        }

        .image-container img {
            width: 300px;
            height: 200px;
            object-fit: cover;
            border-radius: 10px;
            box-shadow: 0 4px 8px rgba(0,0,0,0.2);
            transition: transform 0.3s;
        }

        .image-container img:hover {
            transform: scale(1.05);
        }

        footer {
            background-color: #2e8b57;
            color: white;
            text-align: center;
            padding: 15px;
            position: relative;
            bottom: 0;
            width: 100%;
        }
    </style>
</head>
<body>


<header>
    <h1>Bienvenue sur mon site des Comores </h1>
</header>

<nav>
    <a href="#">Accueil</a>
    <a href="#">Culture</a>
    <a href="#">Tourisme</a>
    <a href="#">Contact</a>
</nav>

<main>
    <h2>Galerie d'images</h2>
    <div class="image-container">
        <img src="./images/comores.png" alt="Image 1">
        <img src="./images/coelacanthe.jpeg" alt="Image 2">
        <img src="./images/moroni.jpeg" alt="Image 3">
        <img src="./images/tourisme.jpeg" alt="Image 4">
    </div>
</main>






    <div class="container">
        <?php if (!isset($_SESSION['admin_logged'])): ?>
            <!-- Formulaire de connexion admin -->
            <div class="card">
                <h1>Connexion Administrateur</h1>
                <?php if (isset($login_error)): ?>
                    <p class="error"><?php echo $login_error; ?></p>
                <?php endif; ?>
                <form method="POST">
                    <div class="form-group">
                        <label for="admin_user">Choisir l'administrateur :</label>
                        <select id="admin_user" name="admin_user" required>
                            <option value="">-- Sélectionnez --</option>
                            <?php foreach ($admins as $user => $pass): ?>
                                <option value="<?php echo htmlspecialchars($user); ?>"><?php echo htmlspecialchars($user); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="password">Mot de passe administrateur:</label>
                        <input type="password" id="password" name="password" required>
                    </div>
                    <button type="submit" name="login" class="btn btn-primary">Se connecter</button>
                </form>
                <p style="margin-top:10px;color: #555;">Pour ajouter un nouveau compte administrateur : éditez le tableau <code>$admins</code> en haut du fichier PHP.</p>
            </div>
        <?php else: ?>
            <!-- Tableau de bord -->
            <div class="nav">
                <h1>Tableau de Bord de Transfert</h1>
                <div>
                    <span style="margin-right:15px;">Connecté en tant que : <strong><?php echo htmlspecialchars($_SESSION['admin_user'] ?? ''); ?></strong></span>
                    <a href="?logout=1"><button class="btn btn-danger">Déconnexion</button></a>
                </div>
            </div>
            
            <div class="actions no-print">
                <button onclick="showSection('send')" class="btn btn-primary">Envoyer de l'argent</button>
                <button onclick="showSection('receive')" class="btn btn-success">Recevoir de l'argent</button>
            </div>
            
            <!-- Section Envoyer de l'argent -->
            <div id="send-section" class="dashboard">
                <div class="card">
                    <h2>Envoyer de l'argent</h2>
                    <?php if (isset($send_error)): ?>
                        <p class="error"><?php echo $send_error; ?></p>
                    <?php endif; ?>
                    
                    <?php if (isset($_SESSION['send_success']) && isset($_SESSION['last_transaction'])): ?>
                        <?php 
                        $transaction = $_SESSION['last_transaction'];
                        $sender_currency = $countries[$transaction['sender_country']] ?? 'EUR';
                        $receiver_currency = $countries[$transaction['receiver_country']] ?? 'EUR';
                        ?>
                        <div class="success-box">
                            <h3>Transfert créé avec succès!</h3>
                            <p>Code de transaction :</p>
                            <div class="code-display">
                                <?php echo $transaction['code']; ?>
                            </div>
                            <p>Donnez ce code au destinataire pour qu'il puisse recevoir l'argent.</p>
                            
                            <!-- Reçu pour impression -->
                            <div class="receipt-print" style="display: none;">
                                <div class="receipt">
                                    <div class="receipt-header">
                                        <h2>Reçu de Transfert</h2>
                                        <p>Date: <?php echo date('d/m/Y H:i', strtotime($transaction['created_at'])); ?></p>
                                    </div>
                                    
                                    <div class="receipt-details">
                                        <h3>Informations de l'expéditeur</h3>
                                        <div>
                                            <span><strong>Nom:</strong></span>
                                            <span><?php echo htmlspecialchars($transaction['sender_name']); ?></span>
                                        </div>
                                        <div>
                                            <span><strong>Téléphone:</strong></span>
                                            <span><?php echo htmlspecialchars($transaction['sender_phone']); ?></span>
                                        </div>
                                        <div>
                                            <span><strong>Pays:</strong></span>
                                            <span><?php echo htmlspecialchars($transaction['sender_country']); ?></span>
                                        </div>
                                        
                                        <h3 style="margin-top: 20px;">Informations du destinataire</h3>
                                        <div>
                                            <span><strong>Nom:</strong></span>
                                            <span><?php echo htmlspecialchars($transaction['receiver_name']); ?></span>
                                        </div>
                                        <div>
                                            <span><strong>Téléphone:</strong></span>
                                            <span><?php echo htmlspecialchars($transaction['receiver_phone']); ?></span>
                                        </div>
                                        <div>
                                            <span><strong>Pays:</strong></span>
                                            <span><?php echo htmlspecialchars($transaction['receiver_country']); ?></span>
                                        </div>
                                        
                                        <h3 style="margin-top: 20px;">Détails du transfert</h3>
                                        <div>
                                            <span><strong>Montant envoyé:</strong></span>
                                            <span><?php echo number_format($transaction['amount'], 2); ?> <?php echo getCurrencySymbol($sender_currency); ?></span>
                                        </div>
                                        <div>
                                            <span><strong>Frais (<?php echo ($transaction['sender_country'] == $transaction['receiver_country']) ? '5%' : '10%'; ?>):</strong></span>
                                            <span><?php echo number_format($transaction['fees'], 2); ?> <?php echo getCurrencySymbol($sender_currency); ?></span>
                                        </div>
                                        <div>
                                            <span><strong>Montant reçu:</strong></span>
                                            <span><?php echo number_format($transaction['converted_amount'], 2); ?> <?php echo getCurrencySymbol($receiver_currency); ?></span>
                                        </div>
                                        <div>
                                            <span><strong>Taux de change:</strong></span>
                                            <span>1 <?php echo $sender_currency; ?> = <?php echo number_format($transaction['converted_amount']/($transaction['amount']-$transaction['fees']), 4); ?> <?php echo $receiver_currency; ?></span>
                                        </div>
                                    </div>
                                    
                                    <div class="receipt-qr">
                                        <img src="<?php echo generateQRCode($transaction['code']); ?>" width="150">
                                        <p>Code: <?php echo $transaction['code']; ?></p>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="no-print">
                                <button onclick="window.print()" class="btn btn-print">Imprimer le reçu</button>
                                <button onclick="window.location.href='?'" class="btn btn-primary">Nouveau transfert</button>
                            </div>
                        </div>
                        <?php
                        unset($_SESSION['send_success']);
                        ?>
                    <?php else: ?>
                        <form method="POST" onsubmit="return validateSendForm()">
                            <div class="form-group">
                                <label for="sender_name">Nom de l'expéditeur:</label>
                                <input type="text" id="sender_name" name="sender_name" required>
                            </div>
                            
                            <div class="form-group">
                                <label for="sender_phone">Téléphone de l'expéditeur:</label>
                                <input type="tel" id="sender_phone" name="sender_phone" required>
                            </div>
                            
                            <div class="form-group">
                                <label for="sender_country">Pays de l'expéditeur:</label>
                                <select id="sender_country" name="sender_country" required onchange="updateConversion()">
                                    <option value="">Sélectionnez un pays</option>
                                    <?php foreach ($countries as $country => $currency): ?>
                                        <option value="<?php echo $country; ?>"><?php echo $country; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="form-group">
                                <label for="receiver_name">Nom du destinataire:</label>
                                <input type="text" id="receiver_name" name="receiver_name" required>
                            </div>
                            
                            <div class="form-group">
                                <label for="receiver_phone">Téléphone du destinataire:</label>
                                <input type="tel" id="receiver_phone" name="receiver_phone" required>
                            </div>
                            
                            <div class="form-group">
                                <label for="receiver_country">Pays du destinataire:</label>
                                <select id="receiver_country" name="receiver_country" required onchange="updateConversion()">
                                    <option value="">Sélectionnez un pays</option>
                                    <?php foreach ($countries as $country => $currency): ?>
                                        <option value="<?php echo $country; ?>"><?php echo $country; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="form-group">
                                <label for="amount">Montant à envoyer:</label>
                                <input type="number" id="amount" name="amount" min="1" step="0.01" required oninput="updateConversion()">
                                <span id="sender_currency"></span>
                            </div>
                            
                            <div id="fees_info" class="fees-info" style="display:none;">
                                <p><strong>Frais de transfert:</strong> <span id="fees_percentage"></span>% (<span id="fees_amount"></span> <span id="fees_currency"></span>)</p>
                                <p><strong>Montant après frais:</strong> <span id="amount_after_fees"></span> <span id="after_fees_currency"></span></p>
                            </div>
                            
                            <div id="conversion_info" class="conversion-info" style="display:none;">
                                <p><strong>Montant reçu:</strong> <span id="converted_amount"></span> <span id="receiver_currency"></span></p>
                                <p><strong>Taux de change:</strong> 1 <span id="from_currency"></span> = <span id="exchange_rate"></span> <span id="to_currency"></span></p>
                            </div>
                            
                            <button type="submit" name="send_money" class="btn btn-primary">Valider le transfert</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
            
            <!-- Section Recevoir de l'argent -->
            <div id="receive-section" class="dashboard" style="display:none;">
                <div class="card">
                    <h2>Recevoir de l'argent</h2>
                    <?php if (isset($receive_error)): ?>
                        <p class="error"><?php echo $receive_error; ?></p>
                    <?php endif; ?>
                    <?php if (isset($receive_success)): ?>
                        <p class="success"><?php echo $receive_success; ?></p>
                    <?php endif; ?>
                    
                    <form method="POST" id="receive-form">
                        <div class="form-group">
                            <label for="code">Code de transaction:</label>
                            <input type="text" id="code" name="code" required value="<?php echo isset($_POST['code']) ? htmlspecialchars($_POST['code']) : ''; ?>">
                        </div>
                        
                        <button type="submit" name="receive_money" class="btn btn-success">Vérifier le code</button>
                        <?php if (isset($_POST['receive_money'])): ?>
                            <button type="button" onclick="resetReceiveForm()" class="btn btn-secondary">Nouvelle vérification</button>
                        <?php endif; ?>
                    </form>
                    
                    <?php if (isset($_SESSION['received_transaction'])): ?>
                        <?php 
                        $transaction = $_SESSION['received_transaction'];
                        $sender_country = $transaction['sender_country'];
                        $receiver_country = $transaction['receiver_country'];
                        $sender_currency = $countries[$sender_country] ?? 'EUR';
                        $receiver_currency = $countries[$receiver_country] ?? 'EUR';
                        ?>
                        <div class="transaction-details">
                            <h3>Détails de la transaction</h3>
                            <p><strong>Expéditeur:</strong> <?php echo htmlspecialchars($transaction['sender_name']); ?></p>
                            <p><strong>Téléphone:</strong> <?php echo htmlspecialchars($transaction['sender_phone']); ?></p>
                            <p><strong>Pays:</strong> <?php echo htmlspecialchars($sender_country); ?></p>
                            <p><strong>Montant envoyé:</strong> 
                                <?php echo number_format($transaction['amount'], 2); ?> <?php echo getCurrencySymbol($sender_currency); ?>
                            </p>
                            <p><strong>Frais:</strong> 
                                <?php echo number_format($transaction['fees'], 2); ?> <?php echo getCurrencySymbol($sender_currency); ?>
                            </p>
                            <p><strong>Destinataire:</strong> <?php echo htmlspecialchars($transaction['receiver_name']); ?></p>
                            <p><strong>Téléphone:</strong> <?php echo htmlspecialchars($transaction['receiver_phone']); ?></p>
                            <p><strong>Montant reçu:</strong> 
                                <?php echo number_format($transaction['converted_amount'], 2); ?> <?php echo getCurrencySymbol($receiver_currency); ?>
                            </p>
                            <p><strong>Date d'envoi:</strong> 
                                <?php echo date('d/m/Y H:i', strtotime($transaction['created_at'])); ?>
                            </p>
                            <p><strong>Date de réception:</strong> 
                                <?php echo date('d/m/Y H:i', strtotime($transaction['used_at'])); ?>
                            </p>
                            <p><strong>Statut:</strong> 
                                <?php echo $transaction['is_used'] ? 'Déjà utilisé' : 'Disponible'; ?>
                            </p>
                            
                            <!-- Reçu pour impression -->
                            <div class="receipt-print" style="display: none;">
                                <div class="receipt">
                                    <div class="receipt-header">
                                        <h2>Reçu de Réception</h2>
                                        <p>Date de réception: <?php echo date('d/m/Y H:i', strtotime($transaction['used_at'])); ?></p>
                                    </div>
                                    
                                    <div class="receipt-details">
                                        <h3>Informations de l'expéditeur</h3>
                                        <div>
                                            <span><strong>Nom:</strong></span>
                                            <span><?php echo htmlspecialchars($transaction['sender_name']); ?></span>
                                        </div>
                                        <div>
                                            <span><strong>Téléphone:</strong></span>
                                            <span><?php echo htmlspecialchars($transaction['sender_phone']); ?></span>
                                        </div>
                                        <div>
                                            <span><strong>Pays:</strong></span>
                                            <span><?php echo htmlspecialchars($sender_country); ?></span>
                                        </div>
                                        
                                        <h3 style="margin-top: 20px;">Informations du destinataire</h3>
                                        <div>
                                            <span><strong>Nom:</strong></span>
                                            <span><?php echo htmlspecialchars($transaction['receiver_name']); ?></span>
                                        </div>
                                        <div>
                                            <span><strong>Téléphone:</strong></span>
                                            <span><?php echo htmlspecialchars($transaction['receiver_phone']); ?></span>
                                        </div>
                                        <div>
                                            <span><strong>Pays:</strong></span>
                                            <span><?php echo htmlspecialchars($receiver_country); ?></span>
                                        </div>
                                        
                                        <h3 style="margin-top: 20px;">Détails du transfert</h3>
                                        <div>
                                            <span><strong>Montant envoyé:</strong></span>
                                            <span><?php echo number_format($transaction['amount'], 2); ?> <?php echo getCurrencySymbol($sender_currency); ?></span>
                                        </div>
                                        <div>
                                            <span><strong>Frais (<?php echo ($transaction['sender_country'] == $transaction['receiver_country']) ? '5%' : '10%'; ?>):</strong></span>
                                            <span><?php echo number_format($transaction['fees'], 2); ?> <?php echo getCurrencySymbol($sender_currency); ?></span>
                                        </div>
                                        <div>
                                            <span><strong>Montant reçu:</strong></span>
                                            <span><?php echo number_format($transaction['converted_amount'], 2); ?> <?php echo getCurrencySymbol($receiver_currency); ?></span>
                                        </div>
                                        <div>
                                            <span><strong>Date d'envoi:</strong></span>
                                            <span><?php echo date('d/m/Y H:i', strtotime($transaction['created_at'])); ?></span>
                                        </div>
                                        <div>
                                            <span><strong>Code de transaction:</strong></span>
                                            <span><?php echo $transaction['code']; ?></span>
                                        </div>
                                    </div>
                                    
                                    <div class="receipt-qr">
                                        <img src="<?php echo generateQRCode($transaction['code']); ?>" width="150">
                                        <p>Code: <?php echo $transaction['code']; ?></p>
                                    </div>
                                </div>
                            </div>
                            
                            <button onclick="window.print()" class="btn btn-print no-print">Imprimer le reçu</button>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <script>
                const countries = <?php echo json_encode($countries); ?>;
                
                function showSection(section) {
                    document.querySelectorAll('.dashboard').forEach(div => {
                        div.style.display = 'none';
                    });
                    document.getElementById(section + '-section').style.display = 'block';
                }
                
                function updateConversion() {
                    const senderCountry = document.getElementById('sender_country').value;
                    const receiverCountry = document.getElementById('receiver_country').value;
                    const amount = parseFloat(document.getElementById('amount').value) || 0;
                    
                    if (senderCountry && receiverCountry && amount > 0) {
                        // Calcul des frais (5% si même pays, 10% si pays différents)
                        const sameCountry = senderCountry === receiverCountry;
                        const feesPercentage = sameCountry ? 5 : 10;
                        const fees = amount * (feesPercentage / 100);
                        const amountAfterFees = amount - fees;
                        
                        // Afficher les frais
                        document.getElementById('fees_info').style.display = 'block';
                        document.getElementById('fees_percentage').textContent = feesPercentage;
                        document.getElementById('fees_amount').textContent = fees.toFixed(2);
                        document.getElementById('amount_after_fees').textContent = amountAfterFees.toFixed(2);
                        
                        // Obtenir les devises
                        const senderCurrency = countries[senderCountry] || 'EUR';
                        const receiverCurrency = countries[receiverCountry] || 'EUR';
                        
                        document.getElementById('fees_currency').textContent = getCurrencySymbol(senderCurrency);
                        document.getElementById('after_fees_currency').textContent = getCurrencySymbol(senderCurrency);
                        
                        // Simulation du taux de change
                        const rate = getExchangeRate(senderCountry, receiverCountry);
                        const convertedAmount = amountAfterFees * rate;
                        
                        document.getElementById('conversion_info').style.display = 'block';
                        document.getElementById('converted_amount').textContent = convertedAmount.toFixed(2);
                        document.getElementById('exchange_rate').textContent = rate.toFixed(4);
                        document.getElementById('from_currency').textContent = getCurrencySymbol(senderCurrency);
                        document.getElementById('to_currency').textContent = getCurrencySymbol(receiverCurrency);
                        document.getElementById('sender_currency').textContent = getCurrencySymbol(senderCurrency);
                        document.getElementById('receiver_currency').textContent = getCurrencySymbol(receiverCurrency);
                    } else {
                        document.getElementById('fees_info').style.display = 'none';
                        document.getElementById('conversion_info').style.display = 'none';
                    }
                }
                
                function getExchangeRate(fromCountry, toCountry) {
                    // En production, vous feriez une requête AJAX au serveur
                    const rates = {
                        'France-Sénégal': 655.957,
                        'France-Comores': 491.968,
                        'Sénégal-France': 0.00152,
                        'Sénégal-Comores': 0.750,
                        'Comores-France': 0.00203,
                        'Comores-Sénégal': 1.333,
                        'France-USA': 1.08,
                        'USA-France': 0.93,
                        'France-UK': 0.86,
                        'UK-France': 1.16,
                        'France-Inde': 89.45,
                        'Inde-France': 0.011,
                        'France-Australie': 1.63,
                        'Australie-France': 0.61,
                        'Allemagne-France': 1.00,
                        'France-Allemagne': 1.00,
                        'France-Qatar': 3.94,
                        'Qatar-France': 0.25
                    };
                    
                    if (fromCountry === toCountry) return 1;
                    
                    const key = fromCountry + '-' + toCountry;
                    return rates[key] || 1;
                }
                
                function getCurrencySymbol(currency_code) {
                    const symbols = {
                        'EUR': '€',
                        'XOF': 'FCFA',
                        'KMF': 'KMF',
                        'USD': '$',
                        'GBP': '£',
                        'MAD': 'MAD',
                        'TND': 'TND',
                        'DZD': 'DZD',
                        'CHF': 'CHF',
                        'CAD': 'CA$',
                        'INR': '₹',
                        'CNY': '¥',
                        'JPY': '¥',
                        'AUD': 'A$',
                        'QAR': 'QR'
                    };
                    return symbols[currency_code] || currency_code;
                }
                
                function validateSendForm() {
                    const senderCountry = document.getElementById('sender_country').value;
                    const receiverCountry = document.getElementById('receiver_country').value;
                    const amount = parseFloat(document.getElementById('amount').value);
                    
                    if (amount <= 0) {
                        alert('Veuillez entrer un montant valide');
                        return false;
                    }
                    
                    return true;
                }
                
                function resetReceiveForm() {
                    document.getElementById('code').value = '';
                    const details = document.querySelector('.transaction-details');
                    if (details) details.remove();
                    const successMsg = document.querySelector('.success');
                    if (successMsg) successMsg.remove();
                    window.location.href = '?reset_receive=1';
                }
                
                // Afficher la section d'envoi par défaut
                showSection('send');
            </script>
        <?php endif; ?>
    </div>
</body>
</html>
