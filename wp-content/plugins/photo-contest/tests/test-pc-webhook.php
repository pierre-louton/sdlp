<?php
/**
 * Test de régression du webhook Stripe, en HTTP réel sur le site local.
 *
 * Usage (PowerShell, à la racine du site) :
 *   wp eval-file wp-content/plugins/photo-contest/tests/test-pc-webhook.php
 *
 * Seul un vrai appel HTTP détecte un point d'entrée branché au mauvais moment
 * (cf. PR #22 : get_query_var() toujours vide à `init`, webhook jamais traité).
 *
 * Confinement :
 * - refuse de tourner hors environnement « local » ;
 * - remplace temporairement pc_settings (clé Stripe factice, secret de webhook connu,
 *   tag « Payé » à 0) et le restaure dans un finally ;
 * - crée son propre candidat, ses photos et ses lignes de paiement, puis les supprime,
 *   ainsi que le contact Fluent CRM créé pour lui ;
 * - ne retire que ses propres événements cron.
 * L'e-mail « Paiement reçu » éventuellement envoyé pendant le test va à une adresse
 * @sdlp.test et est intercepté par le mu-plugin pc-local-mail-catcher.
 */
defined( 'ABSPATH' ) || exit;

if ( 'local' !== wp_get_environment_type() ) {
	WP_CLI::error( 'Ce test modifie la base : il ne tourne qu\'en environnement « local ».' );
}

global $wpdb;
$photos_t   = PC_Database::table( PC_Database::TABLE_PHOTOS );
$payments_t = PC_Database::table( PC_Database::TABLE_PAYMENTS );
$url        = add_query_arg( 'pc_stripe_webhook', '1', home_url( '/' ) );
$secret     = 'whsec_test_' . wp_generate_password( 16, false );
$reference  = 'pi_test_webhook_' . wp_generate_password( 8, false );
$token      = wp_generate_uuid4();
$journal    = WP_CONTENT_DIR . '/pc-mails-local/journal.log';
$reglages   = get_option( 'pc_settings' );

$tests = 0; $echecs = 0;
$verifie = function ( bool $ok, string $libelle ) use ( &$tests, &$echecs ): void {
	$tests++;
	if ( ! $ok ) $echecs++;
	echo ( $ok ? '  ✓ ' : '  ✗ ' ), $libelle, PHP_EOL;
};
$appel = function ( string $methode, string $corps = '', ?string $signature = null ) use ( $url ): array {
	$entetes = [ 'Content-Type' => 'application/json' ];
	if ( null !== $signature ) $entetes['Stripe-Signature'] = $signature;
	$r = wp_remote_request( $url, [ 'method' => $methode, 'body' => $corps, 'headers' => $entetes, 'sslverify' => false, 'timeout' => 30 ] );
	if ( is_wp_error( $r ) ) return [ 0, $r->get_error_message(), '' ];
	return [ (int) wp_remote_retrieve_response_code( $r ), trim( wp_remote_retrieve_body( $r ) ), (string) wp_remote_retrieve_header( $r, 'content-type' ) ];
};
$signe = function ( string $corps, string $cle ) : string {
	$t = time();
	return 't=' . $t . ',v1=' . hash_hmac( 'sha256', $t . '.' . $corps, $cle );
};
// $photos : métadonnée pc_photos (« id:centimes,… ») ; vide = session créée avant son ajout.
// $type et $statut : événement Stripe et payment_status de la session (paiement différé : unpaid).
$evenement = function ( string $jeton, string $photos = '', ?string $ref = null, string $type = 'checkout.session.completed', string $statut = 'paid' ) use ( $reference, &$uid ): string {
	$metadata = [ 'pc_user_id' => (string) $uid, 'pc_payment_token' => $jeton ];
	if ( '' !== $photos ) $metadata['pc_photos'] = $photos;
	return wp_json_encode( [
		'id' => 'evt_test_webhook', 'object' => 'event', 'type' => $type,
		'data' => [ 'object' => [
			'id' => 'cs_test_webhook', 'object' => 'checkout.session', 'payment_intent' => $ref ?? $reference,
			'payment_status' => $statut, 'currency' => 'eur', 'metadata' => $metadata,
		] ],
	] );
};
$nouvelle_photo = function ( string $titre ) use ( $wpdb, $photos_t, &$uid ): int {
	$wpdb->insert( $photos_t, [ 'user_id' => $uid, 'category_id' => 1, 'titre' => $titre, 'nom_fichier' => 'x.jpg',
		'chemin_fichier' => 'x.jpg', 'largeur_px' => 900, 'hauteur_px' => 600, 'ratio_type' => '3_2', 'taille_octets' => 100, 'statut' => 'en_attente' ] );
	return (int) $wpdb->insert_id;
};
// Le site (autre processus) écrit dans la base : relire les options sans le cache du processus CLI.
$frais = function (): void { wp_cache_delete( 'alloptions', 'options' ); wp_cache_delete( 'cron', 'options' ); };
$mes_crons = function () use ( $frais, $reference ): array {
	$frais();
	$liste = [];
	foreach ( (array) _get_cron_array() as $ts => $hooks ) {
		foreach ( $hooks[ PC_Mailer::CRON_PAIEMENT ] ?? [] as $ev ) {
			if ( ( $ev['args'][2] ?? '' ) === $reference ) $liste[] = [ $ts, $ev['args'] ];
		}
	}
	return $liste;
};
$mails_envoyes = function ( string $email ) use ( $journal ): int {
	if ( ! is_readable( $journal ) ) return 0;
	$n = 0;
	foreach ( file( $journal ) as $ligne ) {
		$c = explode( "\t", $ligne );
		if ( ( $c[1] ?? '' ) === $email && str_contains( $c[2] ?? '', 'Paiement' ) ) $n++;
	}
	return $n;
};

$uid = 0; $email = '';
try {
	update_option( 'pc_settings', array_merge( (array) $reglages, [
		'stripe_secret_key'     => 'sk_test_factice_webhook',
		'stripe_webhook_secret' => $secret,
		'fluent_tag_paye'       => 0,
	] ) );

	$email = 'webhook_' . uniqid() . '@sdlp.test';
	$uid   = wp_insert_user( [ 'user_login' => 'pc_test_webhook_' . uniqid(), 'user_pass' => wp_generate_password(), 'user_email' => $email, 'role' => 'pc_candidat' ] );
	if ( is_wp_error( $uid ) ) throw new RuntimeException( $uid->get_error_message() );

	$photos = []; $lignes = [];
	foreach ( [ 1, 2 ] as $i ) {
		$wpdb->insert( $photos_t, [ 'user_id' => $uid, 'category_id' => 1, 'titre' => 'Test webhook ' . $i, 'nom_fichier' => 'x.jpg',
			'chemin_fichier' => 'x.jpg', 'largeur_px' => 900, 'hauteur_px' => 600, 'ratio_type' => '3_2', 'taille_octets' => 100, 'statut' => 'en_attente' ] );
		$photos[] = (int) $wpdb->insert_id;
		$wpdb->insert( $payments_t, [ 'photo_id' => (int) $wpdb->insert_id, 'user_id' => $uid, 'montant_centimes' => 200, 'devise' => 'EUR',
			'statut_paiement' => 'en_attente', 'payment_token' => $token, 'methode' => '' ] );
		$lignes[] = (int) $wpdb->insert_id;
	}
	$ids_lignes = implode( ',', $lignes );
	$nb_en_attente = fn() => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$payments_t} WHERE id IN ({$ids_lignes}) AND statut_paiement = 'en_attente'" );
	$corps = $evenement( $token );

	echo "== Requêtes refusées ==\n";
	[ $code, $rep ] = $appel( 'GET' );
	$verifie( 200 === $code && false !== stripos( $rep, '<html' ), "GET : page normale, pas le webhook ($code)" );
	[ $code, $rep, $type ] = $appel( 'POST', $corps );
	$verifie( 400 === $code, "POST sans signature : 400 ($code : " . substr( $rep, 0, 30 ) . ')' );
	$verifie( str_starts_with( $type, 'text/plain' ), "réponse en text/plain ($type)" );
	[ $code ] = $appel( 'POST', $corps, $signe( $corps, 'whsec_autre_secret' ) );
	$verifie( 400 === $code, "POST signé avec un autre secret : 400 ($code)" );
	$verifie( 2 === $nb_en_attente(), 'lignes toujours en_attente' );

	echo "\n== Jeton inconnu ==\n";
	$inconnu = $evenement( wp_generate_uuid4() );
	[ $code, $rep ] = $appel( 'POST', $inconnu, $signe( $inconnu, $secret ) );
	$verifie( 200 === $code && 'OK' === $rep, "200 « OK » ($code)" );
	$verifie( 2 === $nb_en_attente(), 'aucune ligne modifiée' );

	echo "\n== Paiement reçu ==\n";
	[ $code, $rep ] = $appel( 'POST', $corps, $signe( $corps, $secret ) );
	$verifie( 200 === $code && 'OK' === $rep, "200 « OK » ($code : " . substr( $rep, 0, 30 ) . ')' );
	$rows = $wpdb->get_results( "SELECT statut_paiement, reference_externe, methode, montant_centimes FROM {$payments_t} WHERE id IN ({$ids_lignes})" );
	$verifie( 2 === count( array_filter( $rows, fn( $r ) => 'paiement_recu' === $r->statut_paiement ) ), 'les 2 lignes du jeton en paiement_recu' );
	$verifie( 2 === count( array_filter( $rows, fn( $r ) => $reference === $r->reference_externe && 'stripe_checkout' === $r->methode ) ), 'référence pi_… et méthode stripe_checkout' );
	$verifie( 2 === count( array_filter( $rows, fn( $r ) => 200 === (int) $r->montant_centimes ) ), 'montants inchangés (200)' );
	$ids_photos = implode( ',', $photos );
	$verifie( 2 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$photos_t} WHERE id IN ({$ids_photos}) AND statut = 'en_attente'" ), 'photos toujours en_attente (le paiement ne change pas le statut)' );

	echo "\n== Même événement renvoyé par Stripe ==\n";
	[ $code ] = $appel( 'POST', $corps, $signe( $corps, $secret ) );
	$verifie( 200 === $code, "200 ($code)" );
	// Le cron peut avoir déjà envoyé l'e-mail : on compte planifiés + envoyés.
	$total = count( $mes_crons() ) + $mails_envoyes( $email );
	$verifie( 1 === $total, "un seul e-mail « Paiement reçu » (planifié ou envoyé : $total)" );

	echo "\n== Panier régénéré pendant le paiement ==\n";
	// Le candidat ouvre Stripe (jeton A), puis reclique « Payer » dans un autre onglet :
	// creer_lignes_panier() crée le jeton B et supprime les lignes du jeton A.
	$p3 = $nouvelle_photo( 'Test webhook 3' );
	$p4 = $nouvelle_photo( 'Test webhook 4' );
	$jeton_a = wp_generate_uuid4();
	foreach ( [ $p3, $p4 ] as $p ) {
		$wpdb->insert( $payments_t, [ 'photo_id' => $p, 'user_id' => $uid, 'montant_centimes' => 200, 'devise' => 'EUR',
			'statut_paiement' => 'en_attente', 'payment_token' => $jeton_a, 'methode' => 'stripe_checkout' ] );
	}
	$jeton_b = PC_Payments::get_instance()->creer_lignes_panier( $uid );
	$lignes_34 = fn() => $wpdb->get_results( "SELECT statut_paiement, reference_externe, payment_token, montant_centimes FROM {$payments_t} WHERE photo_id IN ({$p3},{$p4})" );
	$verifie( '' !== $jeton_b && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$payments_t} WHERE payment_token = %s", $jeton_a ) ),
		'préalable : les lignes du jeton A ont disparu, remplacées par celles du jeton B' );

	$ref_a = 'pi_test_regen_a_' . wp_generate_password( 6, false );
	$corps_a = $evenement( $jeton_a, "{$p3}:200,{$p4}:200", $ref_a );
	[ $code ] = $appel( 'POST', $corps_a, $signe( $corps_a, $secret ) );
	$rows = $lignes_34();
	$verifie( 200 === $code, "paiement du jeton A : 200 ($code)" );
	$verifie( 2 === count( $rows ) && 2 === count( array_filter( $rows, fn( $r ) => 'paiement_recu' === $r->statut_paiement && $ref_a === $r->reference_externe ) ),
		'les 2 photos sont payées par la référence A, sans ligne en double (' . count( $rows ) . ' lignes)' );
	$verifie( 2 === count( array_filter( $rows, fn( $r ) => $jeton_a === $r->payment_token && 200 === (int) $r->montant_centimes ) ),
		'lignes rattachées au jeton A payé, montant de la session' );

	$ref_b = 'pi_test_regen_b_' . wp_generate_password( 6, false );
	$corps_b = $evenement( $jeton_b, "{$p3}:200,{$p4}:200", $ref_b );
	[ $code ] = $appel( 'POST', $corps_b, $signe( $corps_b, $secret ) );
	$rows = $lignes_34();
	$verifie( 200 === $code, "second paiement des mêmes photos (jeton B) : 200 ($code)" );
	$verifie( 2 === count( $rows ) && 0 === count( array_filter( $rows, fn( $r ) => $ref_b === $r->reference_externe ) ),
		'double paiement non compté (à rembourser, signalé dans le journal PHP)' );

	[ $code ] = $appel( 'POST', $corps_a, $signe( $corps_a, $secret ) );
	$verifie( 200 === $code && 2 === count( $lignes_34() ), "rejeu du jeton A : rien ne change ($code)" );

	echo "\n== Lignes absentes ==\n";
	$p5 = $nouvelle_photo( 'Test webhook 5 (supprimée)' );
	$p6 = $nouvelle_photo( 'Test webhook 6 (sans ligne)' );
	$wpdb->delete( $photos_t, [ 'id' => $p5 ] );
	$ref_c = 'pi_test_regen_c_' . wp_generate_password( 6, false );
	$corps_c = $evenement( wp_generate_uuid4(), "{$p5}:200,{$p6}:200", $ref_c );
	[ $code ] = $appel( 'POST', $corps_c, $signe( $corps_c, $secret ) );
	$verifie( 200 === $code, "200 ($code)" );
	$verifie( 'paiement_recu' === $wpdb->get_var( $wpdb->prepare( "SELECT statut_paiement FROM {$payments_t} WHERE photo_id = %d AND reference_externe = %s", $p6, $ref_c ) ),
		'photo sans ligne : ligne paiement_recu créée' );
	$verifie( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$payments_t} WHERE photo_id = %d", $p5 ) ),
		'photo supprimée : aucune ligne créée (signalée dans le journal PHP)' );

	echo "\n== Session payée après la clôture ==\n";
	$p7 = $nouvelle_photo( 'Test webhook 7 (refusée)' );
	$wpdb->update( $photos_t, [ 'statut' => 'refusee' ], [ 'id' => $p7 ] );
	$ref_d = 'pi_test_regen_d_' . wp_generate_password( 6, false );
	$corps_d = $evenement( wp_generate_uuid4(), "{$p7}:200", $ref_d );
	[ $code ] = $appel( 'POST', $corps_d, $signe( $corps_d, $secret ) );
	$verifie( 200 === $code && 'paiement_recu' === $wpdb->get_var( $wpdb->prepare( "SELECT statut_paiement FROM {$payments_t} WHERE photo_id = %d AND reference_externe = %s", $p7, $ref_d ) ),
		"paiement enregistré (signalé dans le journal PHP) ($code)" );
	$verifie( 'refusee' === $wpdb->get_var( $wpdb->prepare( "SELECT statut FROM {$photos_t} WHERE id = %d", $p7 ) ), 'la photo reste refusée' );

	echo "\n== Paiement différé (prélèvement SEPA…) ==\n";
	$p8 = $nouvelle_photo( 'Test webhook 8 (SEPA)' );
	$jeton_e = wp_generate_uuid4();
	$wpdb->insert( $payments_t, [ 'photo_id' => $p8, 'user_id' => $uid, 'montant_centimes' => 200, 'devise' => 'EUR',
		'statut_paiement' => 'en_attente', 'payment_token' => $jeton_e, 'methode' => 'stripe_checkout' ] );
	$statut_p8 = fn() => $wpdb->get_var( $wpdb->prepare( "SELECT statut_paiement FROM {$payments_t} WHERE photo_id = %d", $p8 ) );
	$ref_e = 'pi_test_sepa_' . wp_generate_password( 6, false );
	foreach ( [
		[ 'checkout.session.completed', 'unpaid', 'session terminée mais non réglée : rien enregistré' ],
		[ 'checkout.session.async_payment_failed', 'unpaid', 'prélèvement échoué : la photo reste à payer' ],
		[ 'checkout.session.async_payment_succeeded', 'unpaid', 'confirmation sans statut « paid » : rien enregistré' ],
	] as [ $type, $statut, $libelle ] ) {
		$corps_e = $evenement( $jeton_e, "{$p8}:200", $ref_e, $type, $statut );
		[ $code ] = $appel( 'POST', $corps_e, $signe( $corps_e, $secret ) );
		$verifie( 200 === $code && 'en_attente' === $statut_p8(), "$libelle ($code)" );
	}
	$corps_e = $evenement( $jeton_e, "{$p8}:200", $ref_e, 'checkout.session.async_payment_succeeded', 'paid' );
	[ $code ] = $appel( 'POST', $corps_e, $signe( $corps_e, $secret ) );
	$verifie( 200 === $code && 'paiement_recu' === $statut_p8(), "prélèvement réussi (async_payment_succeeded) : paiement enregistré ($code)" );
} catch ( \Throwable $e ) {
	$echecs++;
	echo '  ✗ Erreur : ', $e->getMessage(), PHP_EOL;
} finally {
	update_option( 'pc_settings', $reglages );
	foreach ( $mes_crons() as [ $ts, $args ] ) wp_unschedule_event( $ts, PC_Mailer::CRON_PAIEMENT, $args );
	if ( $uid && ! is_wp_error( $uid ) ) {
		// Autres événements cron programmés pour ce candidat (vérification e-mail, etc.).
		foreach ( (array) _get_cron_array() as $ts => $hooks ) {
			foreach ( $hooks as $hook => $evs ) {
				if ( ! str_starts_with( $hook, 'pc_' ) ) continue;
				foreach ( $evs as $ev ) {
					if ( ( $ev['args'][0] ?? null ) === $uid ) wp_unschedule_event( $ts, $hook, $ev['args'] );
				}
			}
		}
		$wpdb->delete( $payments_t, [ 'user_id' => $uid ] );
		$wpdb->delete( $photos_t, [ 'user_id' => $uid ] );
		$wpdb->delete( PC_Database::table( PC_Database::TABLE_PROFILES ), [ 'user_id' => $uid ] );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $uid );
		if ( class_exists( '\FluentCrm\App\Models\Subscriber' ) ) {
			$contact = \FluentCrm\App\Models\Subscriber::where( 'email', $email )->first();
			if ( $contact ) \FluentCrm\App\Services\Helper::deleteContacts( [ $contact->id ] );
		}
	}
	echo "\nNettoyage : réglages restaurés, candidat, photos, paiements, contact et tâches cron de test supprimés\n";
}

echo "\n--------------------------------------------\n";
echo "$tests tests · $echecs échecs\n";
if ( $echecs > 0 ) WP_CLI::halt( 1 );
