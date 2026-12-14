<?php
/**
 * Template : Inscription publique au concours SDLP
 * Shortcode : [photo_contest_inscription]
 * Variables : $logo_url, $nom_concours, $connexion_url, $nonce_inscription
 *
 * Le règlement n'est pas accepté ici : il l'est une seule fois, à l'étape profil
 * (PC_Profile::accept_reglement()), après la vérification de l'email.
 */
defined( 'ABSPATH' ) || exit;
?>
<div class="pc-login-wrap pc-inscription-wrap">
  <div class="pcl-card" style="max-width:480px;">

    <!-- En-tête -->
    <div class="pcl-header">
      <?php if ( $logo_url ) : ?>
        <img class="pcl-logo" src="<?php echo esc_url( $logo_url ); ?>"
             alt="<?php echo esc_attr( $nom_concours ); ?>">
      <?php else : ?>
        <p class="pcl-nom"><?php echo esc_html( $nom_concours ); ?></p>
      <?php endif; ?>
      <p class="pcl-baseline"><?php esc_html_e( 'Inscription au concours', PC_TEXT_DOMAIN ); ?></p>
    </div>

    <!-- Panneau formulaire -->
    <div id="pci-panel-form">

      <div id="pci-error" class="pcl-error" style="display:none">
        <span class="pcl-error__dot"></span>
        <span id="pci-error-msg"></span>
      </div>

      <form class="pcl-form" id="pci-form" novalidate>
        <input type="hidden" id="pci-nonce" value="<?php echo esc_attr( $nonce_inscription ); ?>">

        <!-- Email -->
        <div class="pcl-field">
          <label class="pcl-field__lbl" for="pci-email">
            <?php esc_html_e( 'Adresse email *', PC_TEXT_DOMAIN ); ?>
          </label>
          <input class="pcl-field__input" type="email" id="pci-email"
                 name="email" autocomplete="email" required
                 placeholder="<?php esc_attr_e( 'votre@email.com', PC_TEXT_DOMAIN ); ?>">
        </div>

        <!-- Mot de passe -->
        <div class="pcl-field">
          <label class="pcl-field__lbl" for="pci-pwd">
            <?php esc_html_e( 'Mot de passe (8 caractères min.) *', PC_TEXT_DOMAIN ); ?>
          </label>
          <input class="pcl-field__input" type="password" id="pci-pwd"
                 name="password" autocomplete="new-password" minlength="8" required>
        </div>

        <!-- Confirmation mot de passe -->
        <div class="pcl-field">
          <label class="pcl-field__lbl" for="pci-pwd2">
            <?php esc_html_e( 'Confirmer le mot de passe *', PC_TEXT_DOMAIN ); ?>
          </label>
          <input class="pcl-field__input" type="password" id="pci-pwd2"
                 name="password2" autocomplete="new-password" required>
        </div>

        <!-- Étapes suivantes -->
        <p class="pcl-mention pci-etapes">
          <?php esc_html_e( 'Après la confirmation de votre email, vous compléterez votre profil et accepterez le règlement du concours avant de déposer vos photos.', PC_TEXT_DOMAIN ); ?>
        </p>

        <!-- Bouton -->
        <button class="pcl-submit" type="submit" id="pci-btn">
          <?php esc_html_e( 'Créer mon compte', PC_TEXT_DOMAIN ); ?>
        </button>

        <p class="pcl-mention" style="margin-top:14px;">
          <?php esc_html_e( 'Un email de confirmation vous sera envoyé. Vérifiez vos spams.', PC_TEXT_DOMAIN ); ?>
        </p>
      </form>

      <div class="pcl-footer" style="margin-top:20px;text-align:center;">
        <?php esc_html_e( 'Déjà inscrit ?', PC_TEXT_DOMAIN ); ?>
        <a href="<?php echo esc_url( $connexion_url ); ?>" class="pcl-link">
          <?php esc_html_e( 'Se connecter', PC_TEXT_DOMAIN ); ?>
        </a>
      </div>

    </div><!-- #pci-panel-form -->

    <!-- Panneau succès -->
    <div id="pci-panel-succes" style="display:none;">
      <div class="pcl-success" style="display:flex;margin-bottom:20px;">
        <span class="pcl-success__dot"></span>
        <span><?php esc_html_e( 'Compte créé avec succès !', PC_TEXT_DOMAIN ); ?></span>
      </div>
      <div style="background:#0a2518;border:1px solid #1a4030;border-radius:10px;padding:20px;color:#e8e6e1;font-family:DM Sans,sans-serif;font-size:14px;line-height:1.6;">
        <p style="margin-bottom:10px;">
          <?php esc_html_e( 'Un email de confirmation a été envoyé à l\'adresse que vous avez indiquée.', PC_TEXT_DOMAIN ); ?>
        </p>
        <p style="margin-bottom:10px;">
          <strong><?php esc_html_e( 'Étape suivante :', PC_TEXT_DOMAIN ); ?></strong>
          <?php esc_html_e( 'Cliquez sur le lien dans l\'email pour activer votre compte, puis complétez votre profil.', PC_TEXT_DOMAIN ); ?>
        </p>
        <p style="color:#888480;font-size:12px;">
          <?php esc_html_e( 'Vous n\'avez pas reçu l\'email ? Vérifiez votre dossier spam.', PC_TEXT_DOMAIN ); ?>
        </p>
      </div>
      <div style="text-align:center;margin-top:20px;">
        <a href="<?php echo esc_url( $connexion_url ); ?>" class="pcl-submit"
           style="display:inline-block;text-decoration:none;">
          <?php esc_html_e( '← Retour à la connexion', PC_TEXT_DOMAIN ); ?>
        </a>
      </div>
    </div>

  </div><!-- .pcl-card -->
</div><!-- .pc-inscription-wrap -->

<style>
.pci-etapes { margin: 4px 0 16px; text-align: left; }
.pcl-submit:disabled { opacity: .4; cursor: not-allowed; }
</style>

<script>
(function () {
  var form   = document.getElementById('pci-form');
  var btn    = document.getElementById('pci-btn');
  var errDiv = document.getElementById('pci-error');
  var errMsg = document.getElementById('pci-error-msg');
  var libelleBtn = '<?php echo esc_js( __( 'Créer mon compte', PC_TEXT_DOMAIN ) ); ?>';

  if (!form) return;

  // ── Soumission AJAX ────────────────────────────────────────────────
  form.addEventListener('submit', function (e) {
    e.preventDefault();

    var pwd1 = document.getElementById('pci-pwd').value;
    var pwd2 = document.getElementById('pci-pwd2').value;

    if (pwd1.length < 8) {
      afficherErreur('<?php echo esc_js( __( 'Le mot de passe doit contenir au moins 8 caractères.', PC_TEXT_DOMAIN ) ); ?>');
      return;
    }
    if (pwd1 !== pwd2) {
      afficherErreur('<?php echo esc_js( __( 'Les mots de passe ne correspondent pas.', PC_TEXT_DOMAIN ) ); ?>');
      return;
    }

    btn.disabled = true;
    btn.textContent = '<?php echo esc_js( __( 'Création en cours…', PC_TEXT_DOMAIN ) ); ?>';
    errDiv.style.display = 'none';

    var fd = new FormData(form);
    fd.append('action', 'pc_register');
    fd.append('nonce', document.getElementById('pci-nonce').value);

    fetch('<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>', {
      method: 'POST', body: fd, credentials: 'same-origin',
    })
    .then(function (r) { return r.json(); })
    .then(function (res) {
      if (res.success) {
        document.getElementById('pci-panel-form').style.display = 'none';
        document.getElementById('pci-panel-succes').style.display = 'block';
      } else {
        afficherErreur(res.data && res.data.message
          ? res.data.message
          : '<?php echo esc_js( __( 'Une erreur est survenue.', PC_TEXT_DOMAIN ) ); ?>');
        btn.disabled = false;
        btn.textContent = libelleBtn;
      }
    })
    .catch(function () {
      afficherErreur('<?php echo esc_js( __( 'Erreur réseau. Veuillez réessayer.', PC_TEXT_DOMAIN ) ); ?>');
      btn.disabled = false;
      btn.textContent = libelleBtn;
    });
  });

  function afficherErreur(msg) {
    errMsg.textContent = msg;
    errDiv.style.display = 'flex';
    errDiv.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }
})();
</script>
