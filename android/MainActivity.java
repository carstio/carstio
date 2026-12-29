package org.carstio.android;

import android.app.Activity;
import android.app.AlertDialog;
import android.content.ActivityNotFoundException;
import android.content.ContentValues;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.graphics.Color;
import android.net.ConnectivityManager;
import android.net.Network;
import android.net.NetworkCapabilities;
import android.net.NetworkRequest;
import android.net.Uri;
import android.os.Bundle;
import android.provider.MediaStore;
import android.view.Gravity;
import android.view.ViewGroup;
import android.view.WindowInsets;
import android.webkit.CookieManager;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.TextView;
import android.widget.Toast;

import java.io.IOException;
import java.io.InputStream;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.HashSet;
import java.util.Objects;
import java.util.Set;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * Carstio en plein écran, avec des commandes explicites (activer / désactiver / renommer)
 * vers le tunnel de l'application WireGuard.
 *
 * Le paquet Java est fixe (org.carstio.android) : l'applicationId et le label sont injectés
 * à la construction par construire.sh (APP_PACKAGE / APP_NAME), via le manifeste gabarit et
 * les classes R générées par aapt2 --custom-package. L'URL de Carstio vient de
 * res/values/carstio.xml (R.string.carstio_url) ; le HTTP en clair n'est autorisé que pour
 * l'hôte déclaré dans res/xml/network_security_config.xml — modifier les deux ensemble.
 *
 * L'application ne déduit jamais l'état du tunnel : les diffusions à WireGuard ne sont
 * confirmées que par « commande envoyée », et le rappel réseau n'annonce qu'une détection
 * VPN générique. La joignabilité exige un VPN encore valide et la page de connexion Carstio
 * (sonde HTTP bornée, sans redirection, sur un executor d'arrière-plan). Le WebView reste local
 * tant que le processus n'est pas lié (bindProcessToNetwork) à ce réseau vérifié.
 */
public class MainActivity extends Activity {
    private static final String WIREGUARD = "com.wireguard.android";
    private static final String PERMISSION = "com.wireguard.android.permission.CONTROL_TUNNELS";
    private static final int CHOISIR_FICHIER = 1;
    private static final int DELAI_CONNEXION_MS = 5000;
    private static final int DELAI_LECTURE_MS = 30000;

    private static final int BASE = Color.rgb(30, 30, 46);
    private static final int TEXTE = Color.rgb(205, 214, 244);
    private static final int VERT = Color.rgb(166, 227, 161);
    private static final int ROUGE = Color.rgb(243, 139, 168);

    private WebView page;
    private TextView labelVpn;
    private TextView labelCarstio;
    private SharedPreferences reglages;
    private ConnectivityManager reseau;
    private ConnectivityManager.NetworkCallback veilleVpn;
    private final ExecutorService taches = Executors.newSingleThreadExecutor();
    private final Set<Network> reseauxVpn = new HashSet<>();
    private String urlCarstio;
    private Network reseauCarstio;
    private String actionEnAttente;
    private boolean enErreur;
    private ValueCallback<Uri[]> fichiers;
    private Uri photo;

    @Override
    protected void onCreate(Bundle etat) {
        super.onCreate(etat);
        urlCarstio = getString(R.string.carstio_url);
        reglages = getSharedPreferences("carstio", MODE_PRIVATE);
        reseau = getSystemService(ConnectivityManager.class);

        LinearLayout racine = new LinearLayout(this);
        racine.setOrientation(LinearLayout.VERTICAL);
        racine.setBackgroundColor(BASE);
        racine.setOnApplyWindowInsetsListener((vue, marges) -> {
            android.graphics.Insets i = marges.getInsets(WindowInsets.Type.systemBars() | WindowInsets.Type.ime());
            vue.setPadding(i.left, i.top, i.right, i.bottom);
            return WindowInsets.CONSUMED;
        });

        LinearLayout barre = new LinearLayout(this);
        barre.setGravity(Gravity.CENTER_VERTICAL);
        barre.setPadding(px(14), px(4), px(8), px(4));
        TextView titre = new TextView(this);
        // Le titre est le label de l'application (APP_NAME à la construction), jamais en dur.
        titre.setText(getApplicationInfo().loadLabel(getPackageManager()));
        titre.setTextColor(TEXTE);
        titre.setTextSize(16);
        barre.addView(titre, new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1));
        TextView bouton = new TextView(this);
        bouton.setText("Tunnel…");
        bouton.setTextColor(TEXTE);
        bouton.setTextSize(14);
        bouton.setGravity(Gravity.CENTER);
        bouton.setMinHeight(px(40));
        bouton.setMinWidth(px(120));
        bouton.setOnClickListener(v -> dialogueTunnel());
        barre.addView(bouton);
        racine.addView(barre);

        LinearLayout statuts = new LinearLayout(this);
        statuts.setOrientation(LinearLayout.HORIZONTAL);
        statuts.setGravity(Gravity.CENTER_VERTICAL);
        statuts.setPadding(px(14), 0, px(14), px(4));
        labelVpn = new TextView(this);
        labelVpn.setTextSize(12);
        statuts.addView(labelVpn, new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1));
        labelCarstio = new TextView(this);
        labelCarstio.setTextSize(12);
        labelCarstio.setGravity(Gravity.END);
        statuts.addView(labelCarstio, new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1));
        racine.addView(statuts);

        page = new WebView(this);
        page.getSettings().setJavaScriptEnabled(true);
        page.getSettings().setDomStorageEnabled(true);
        page.setBackgroundColor(BASE);
        page.setWebViewClient(new Navigation());
        page.setWebChromeClient(new Fichiers());
        page.setDownloadListener((url, agent, disposition, type, taille) -> telecharger(url, disposition, type));
        racine.addView(page, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, 0, 1));
        setContentView(racine);
        afficherVpn(false);
        afficherCarstio(null);

        // Aucun trafic Carstio avant la validation d'un VPN et la liaison du processus.
        page.loadDataWithBaseURL(null,
                "<meta name=viewport content='width=device-width'>"
                + "<body style='background:#1e1e2e;color:#cdd6f4;font-family:sans-serif;text-align:center;padding:3rem 1rem'>"
                + "<h2>En attente du tunnel WireGuard</h2><p>Utilise le bouton « Tunnel… » pour l'activer.</p>",
                "text/html", "utf-8", null);
    }

    @Override
    protected void onStart() {
        super.onStart();
        // Un tunnel divisé n'est pas forcément le réseau par défaut : chaque VPN est sondé.
        NetworkRequest vpn = new NetworkRequest.Builder()
                .addTransportType(NetworkCapabilities.TRANSPORT_VPN)
                .removeCapability(NetworkCapabilities.NET_CAPABILITY_NOT_VPN)
                .build();
        reseauxVpn.clear();
        veilleVpn = new ConnectivityManager.NetworkCallback() {
            @Override
            public void onAvailable(Network n) {
                runOnUiThread(() -> {
                    reseauxVpn.add(n);
                    afficherVpn(true);
                });
                taches.execute(() -> sonder(n));
            }

            @Override
            public void onLost(Network n) {
                runOnUiThread(() -> {
                    reseauxVpn.remove(n);
                    afficherVpn(!reseauxVpn.isEmpty());
                    if (n.equals(reseauCarstio)) {
                        reseauCarstio = null;
                        reseau.bindProcessToNetwork(null);
                        afficherCarstio(null);
                        page.stopLoading();
                        page.loadUrl("about:blank");
                    } else if (reseauxVpn.isEmpty() && reseauCarstio == null) {
                        afficherCarstio(false);
                    }
                });
            }
        };
        Network actif = reseau.getActiveNetwork();
        NetworkCapabilities caps = actif == null ? null : reseau.getNetworkCapabilities(actif);
        afficherVpn(caps != null && caps.hasTransport(NetworkCapabilities.TRANSPORT_VPN));
        reseau.registerNetworkCallback(vpn, veilleVpn);
    }

    @Override
    protected void onStop() {
        reseau.unregisterNetworkCallback(veilleVpn);
        reseau.bindProcessToNetwork(null);
        reseauCarstio = null;
        reseauxVpn.clear();
        page.stopLoading();
        page.loadUrl("about:blank");
        CookieManager.getInstance().flush();
        super.onStop();
    }

    @Override
    protected void onDestroy() {
        taches.shutdown();
        super.onDestroy();
    }

    @Override
    public void onBackPressed() {
        if (page.canGoBack()) {
            page.goBack();
        } else {
            super.onBackPressed();
        }
    }

    private int px(int dp) {
        return Math.round(dp * getResources().getDisplayMetrics().density);
    }

    private void afficherVpn(boolean detecte) {
        labelVpn.setText(detecte ? "VPN détecté" : "Aucun VPN détecté");
        labelVpn.setTextColor(detecte ? VERT : ROUGE);
    }

    /** @param joignable null = vérification en cours. */
    private void afficherCarstio(Boolean joignable) {
        if (joignable == null) {
            labelCarstio.setText("Carstio : vérification…");
            labelCarstio.setTextColor(TEXTE);
        } else if (joignable) {
            labelCarstio.setText("Carstio joignable");
            labelCarstio.setTextColor(VERT);
        } else {
            labelCarstio.setText("Carstio injoignable");
            labelCarstio.setTextColor(ROUGE);
        }
    }

    private boolean reseauVpnValide(Network n) {
        NetworkCapabilities caps = reseau.getNetworkCapabilities(n);
        return caps != null && caps.hasTransport(NetworkCapabilities.TRANSPORT_VPN);
    }

    /**
     * Exige un VPN toujours valide et la page de connexion Carstio en HTTP 200.
     * Aucun contenu distant n'est chargé avant la liaison effective du processus.
     */
    private void sonder(Network n) {
        runOnUiThread(() -> {
            if (reseauCarstio == null) {
                afficherCarstio(null);
            }
        });
        boolean joignable = false;
        HttpURLConnection connexion = null;
        try {
            if (!reseauVpnValide(n)) {
                throw new IOException("Réseau VPN perdu");
            }
            URL base = new URL(urlCarstio);
            connexion = (HttpURLConnection) n.openConnection(new URL(base, "/login"));
            connexion.setConnectTimeout(DELAI_CONNEXION_MS);
            connexion.setReadTimeout(DELAI_CONNEXION_MS);
            connexion.setInstanceFollowRedirects(false);
            connexion.setRequestProperty("Connection", "close");
            connexion.setRequestProperty("Accept-Encoding", "identity");
            if (connexion.getResponseCode() != HttpURLConnection.HTTP_OK) {
                throw new IOException("Page de connexion inattendue");
            }
            String corps;
            try (InputStream entree = connexion.getInputStream()) {
                corps = new String(entree.readNBytes(65536), StandardCharsets.UTF_8);
            }
            joignable = corps.contains("name=\"_username\"") && corps.contains("name=\"_password\"");
        } catch (IOException e) {
            joignable = false;
        } finally {
            if (connexion != null) {
                connexion.disconnect();
            }
        }
        boolean ok = joignable;
        runOnUiThread(() -> {
            // Une sonde terminée après onLost ne doit jamais réactiver ce réseau.
            if (!reseauxVpn.contains(n) || !reseauVpnValide(n)) {
                return;
            }
            // Ne pas laisser un échec secondaire masquer un réseau déjà joignable.
            if (!ok && reseauCarstio != null && !n.equals(reseauCarstio)) {
                return;
            }
            if (ok) {
                boolean nouveau = !n.equals(reseauCarstio);
                if (!reseau.bindProcessToNetwork(n)) {
                    if (n.equals(reseauCarstio)) {
                        reseauCarstio = null;
                        reseau.bindProcessToNetwork(null);
                        afficherCarstio(false);
                        page.loadUrl("about:blank");
                    }
                    return;
                }
                reseauCarstio = n;
                afficherCarstio(true);
                if (nouveau || enErreur) {
                    enErreur = false;
                    page.loadUrl(urlCarstio);
                }
            } else if (n.equals(reseauCarstio)) {
                reseauCarstio = null;
                reseau.bindProcessToNetwork(null);
                afficherCarstio(false);
                page.stopLoading();
                page.loadUrl("about:blank");
            } else if (reseauCarstio == null) {
                afficherCarstio(false);
            }
        });
    }

    private String tunnel() {
        String nom = reglages.getString("tunnel", null);
        return nom == null || nom.trim().isEmpty() ? "carstio" : nom;
    }

    /** Actions explicites sur le tunnel enregistré, jamais une bascule déduite de l'état VPN. */
    private void dialogueTunnel() {
        // Une installation existante peut encore utiliser l'ancien défaut « Carstio ».
        // On demande le nom avant le premier ordre au lieu de deviner et d'agir sur le mauvais tunnel.
        String enregistre = reglages.getString("tunnel", null);
        if (enregistre == null || enregistre.trim().isEmpty()) {
            renommerTunnel();
            return;
        }
        String nom = tunnel();
        String[] actions = {
                "Activer « " + nom + " »",
                "Désactiver « " + nom + " »",
                "Renommer le tunnel…"
        };
        new AlertDialog.Builder(this)
                .setTitle("Tunnel WireGuard")
                .setItems(actions, (d, lequel) -> {
                    if (lequel == 0) {
                        envoyerCommande("SET_TUNNEL_UP");
                    } else if (lequel == 1) {
                        envoyerCommande("SET_TUNNEL_DOWN");
                    } else {
                        renommerTunnel();
                    }
                })
                .show();
    }

    /**
     * Envoie l'ordre à WireGuard. Le toast confirme seulement l'envoi de la commande :
     * l'application ne connaît pas l'état réel du tunnel.
     */
    private void envoyerCommande(String action) {
        try {
            getPackageManager().getPackageInfo(WIREGUARD, 0);
        } catch (PackageManager.NameNotFoundException e) {
            message("Installe d'abord l'application WireGuard.");
            return;
        }
        if (checkSelfPermission(PERMISSION) != PackageManager.PERMISSION_GRANTED) {
            actionEnAttente = action;
            requestPermissions(new String[] {PERMISSION}, 0);
            return;
        }
        Intent ordre = new Intent("com.wireguard.android.action." + action);
        ordre.setPackage(WIREGUARD);
        ordre.putExtra("tunnel", tunnel());
        sendBroadcast(ordre);
        message("Commande envoyée à WireGuard.");
    }

    @Override
    public void onRequestPermissionsResult(int code, String[] permissions, int[] reponses) {
        if (reponses.length > 0 && reponses[0] == PackageManager.PERMISSION_GRANTED) {
            String action = actionEnAttente;
            actionEnAttente = null;
            if (action != null) {
                envoyerCommande(action);
            }
        } else {
            actionEnAttente = null;
            message("Sans cette autorisation, utilise l'application WireGuard.");
        }
    }

    private void renommerTunnel() {
        EditText champ = new EditText(this);
        champ.setText(tunnel());
        champ.setSingleLine(true);
        AlertDialog dialogue = new AlertDialog.Builder(this)
                .setTitle("Nom du tunnel dans WireGuard")
                .setView(champ)
                .setPositiveButton("Enregistrer", null)
                .setNegativeButton("Annuler", null)
                .create();
        // Valide sans fermer le dialogue : un nom vide est refusé.
        dialogue.setOnShowListener(d -> dialogue.getButton(AlertDialog.BUTTON_POSITIVE).setOnClickListener(v -> {
            String nom = champ.getText().toString().trim();
            if (nom.isEmpty()) {
                champ.setError("Le nom du tunnel ne peut pas être vide.");
                return;
            }
            reglages.edit().putString("tunnel", nom).apply();
            dialogue.dismiss();
        }));
        dialogue.show();
    }

    private void message(String texte) {
        Toast.makeText(this, texte, Toast.LENGTH_LONG).show();
    }

    /** N'accepte que le schéma, l'hôte et le port exacts de Carstio, sans user-info. */
    private boolean chezCarstio(Uri url) {
        Uri base = Uri.parse(urlCarstio);
        return Objects.equals(base.getScheme(), url.getScheme())
                && Objects.equals(base.getHost(), url.getHost())
                && base.getPort() == url.getPort()
                && url.getUserInfo() == null;
    }

    private void ouvrirAilleurs(Uri url) {
        try {
            startActivity(new Intent(Intent.ACTION_VIEW, url));
        } catch (ActivityNotFoundException e) {
            message("Aucune application pour ouvrir ce lien.");
        }
    }

    /**
     * Téléchargement interne, via le réseau qui a été vérifié comme joignant Carstio :
     * pas de DownloadManager, pas de redirection suivie, flux copié vers MediaStore.Downloads
     * et ligne supprimée en cas d'échec.
     */
    private void telecharger(String url, String disposition, String type) {
        Uri uri = Uri.parse(url);
        if (!chezCarstio(uri)) {
            ouvrirAilleurs(uri);
            return;
        }
        Network n = reseauCarstio;
        if (n == null) {
            message("Carstio n'est pas joignable : téléchargement annulé.");
            return;
        }
        String nom = URLUtil.guessFileName(url, disposition, type);
        String cookie = CookieManager.getInstance().getCookie(url);
        message("Téléchargement de " + nom + "…");
        taches.execute(() -> telechargerSur(n, url, nom, type, cookie));
    }

    private void telechargerSur(Network n, String url, String nom, String type, String cookie) {
        HttpURLConnection connexion = null;
        Uri cible = null;
        try {
            if (!reseauVpnValide(n)) {
                throw new IOException("Réseau VPN perdu");
            }
            connexion = (HttpURLConnection) n.openConnection(new URL(url));
            connexion.setConnectTimeout(DELAI_CONNEXION_MS);
            connexion.setReadTimeout(DELAI_LECTURE_MS);
            connexion.setInstanceFollowRedirects(false);
            if (cookie != null) {
                connexion.setRequestProperty("Cookie", cookie);
            }
            int code = connexion.getResponseCode();
            if (code >= 300 && code < 400) {
                throw new IOException("Redirection HTTP " + code + " non suivie");
            }
            if (code >= 400) {
                throw new IOException("HTTP " + code);
            }
            ContentValues infos = new ContentValues();
            infos.put(MediaStore.Downloads.DISPLAY_NAME, nom);
            infos.put(MediaStore.Downloads.MIME_TYPE, type);
            infos.put(MediaStore.Downloads.IS_PENDING, 1);
            cible = getContentResolver().insert(
                    MediaStore.Downloads.getContentUri(MediaStore.VOLUME_EXTERNAL_PRIMARY), infos);
            if (cible == null) {
                throw new IOException("MediaStore a refusé l insertion");
            }
            try (InputStream entree = connexion.getInputStream();
                    OutputStream sortie = getContentResolver().openOutputStream(cible)) {
                if (sortie == null) {
                    throw new IOException("Flux de sortie impossible");
                }
                byte[] tampon = new byte[16384];
                int lus;
                while ((lus = entree.read(tampon)) != -1) {
                    sortie.write(tampon, 0, lus);
                }
            }
            infos.clear();
            infos.put(MediaStore.Downloads.IS_PENDING, 0);
            getContentResolver().update(cible, infos, null, null);
            runOnUiThread(() -> message("Téléchargé : " + nom));
        } catch (Exception e) {
            if (cible != null) {
                getContentResolver().delete(cible, null, null);
            }
            runOnUiThread(() -> message("Échec du téléchargement de " + nom));
        } finally {
            if (connexion != null) {
                connexion.disconnect();
            }
        }
    }

    private final class Navigation extends WebViewClient {
        @Override
        public boolean shouldOverrideUrlLoading(WebView vue, WebResourceRequest demande) {
            Uri url = demande.getUrl();
            if (chezCarstio(url)) {
                return false;
            }
            // tel:, sms:, mailto:, carte, signature : l'application du téléphone s'en charge.
            ouvrirAilleurs(url);
            return true;
        }

        @Override
        public void onPageStarted(WebView vue, String url, android.graphics.Bitmap icone) {
            if (url.startsWith("http")) {
                enErreur = false;
            }
        }

        @Override
        public void onReceivedError(WebView vue, WebResourceRequest demande, WebResourceError erreur) {
            if (demande.isForMainFrame()) {
                enErreur = true;
                vue.loadDataWithBaseURL(urlCarstio,
                        "<meta name=viewport content='width=device-width'>"
                        + "<body style='background:#1e1e2e;color:#cdd6f4;font-family:sans-serif;text-align:center;padding:3rem 1rem'>"
                        + "<h2>Carstio ne répond pas</h2><p>Active le tunnel avec le bouton « Tunnel… » en haut, "
                        + "et vérifie que le PC est allumé.</p>"
                        + "<p><a style='color:#b4befe;font-size:1.2rem' href='" + urlCarstio + "'>Réessayer</a></p>",
                        "text/html", "utf-8", null);
            }
        }
    }

    private final class Fichiers extends WebChromeClient {
        @Override
        public boolean onShowFileChooser(WebView vue, ValueCallback<Uri[]> retour, FileChooserParams params) {
            if (fichiers != null) {
                fichiers.onReceiveValue(null);
            }
            fichiers = retour;
            Intent choix = params.createIntent();
            choix.putExtra(Intent.EXTRA_ALLOW_MULTIPLE, params.getMode() == FileChooserParams.MODE_OPEN_MULTIPLE);
            Intent selecteur = Intent.createChooser(choix, "Ajouter un fichier");

            // Propose aussi de prendre la photo sur le moment.
            ContentValues infos = new ContentValues();
            infos.put(MediaStore.Images.Media.DISPLAY_NAME, "carstio-" + System.currentTimeMillis() + ".jpg");
            infos.put(MediaStore.Images.Media.MIME_TYPE, "image/jpeg");
            photo = getContentResolver().insert(MediaStore.Images.Media.EXTERNAL_CONTENT_URI, infos);
            if (photo != null) {
                Intent appareil = new Intent(MediaStore.ACTION_IMAGE_CAPTURE).putExtra(MediaStore.EXTRA_OUTPUT, photo);
                selecteur.putExtra(Intent.EXTRA_INITIAL_INTENTS, new Intent[] {appareil});
            }
            startActivityForResult(selecteur, CHOISIR_FICHIER);
            return true;
        }
    }

    @Override
    protected void onActivityResult(int code, int resultat, Intent donnees) {
        if (code != CHOISIR_FICHIER || fichiers == null) {
            return;
        }
        Uri[] choisis = null;
        boolean depuisAppareil = donnees == null || (donnees.getData() == null && donnees.getClipData() == null);
        if (resultat == RESULT_OK) {
            if (depuisAppareil) {
                choisis = photo == null ? null : new Uri[] {photo};
            } else if (donnees.getClipData() != null) {
                choisis = new Uri[donnees.getClipData().getItemCount()];
                for (int i = 0; i < choisis.length; i++) {
                    choisis[i] = donnees.getClipData().getItemAt(i).getUri();
                }
            } else {
                choisis = new Uri[] {donnees.getData()};
            }
        }
        // La ligne réservée pour la photo ne sert à rien si elle n'a pas été prise.
        if (photo != null && !(resultat == RESULT_OK && depuisAppareil)) {
            getContentResolver().delete(photo, null, null);
        }
        photo = null;
        fichiers.onReceiveValue(choisis);
        fichiers = null;
    }
}
