#!/usr/bin/env bash
# Fabrique var/appli/<APP_PACKAGE>.apk, sans Gradle.
#
# Configurable à la construction, sans toucher aux sources Java :
#   APP_PACKAGE  applicationId (défaut : org.carstio.android)
#   APP_NAME     label de l'application (défaut : Carstio ; pas de guillemet double)
# Exemple : APP_PACKAGE=com.flomeca.carstio APP_NAME="Flo Méca" ./construire.sh
#
# Le paquet Java reste org.carstio.android : aapt2 link --custom-package génère les
# classes R dans ce paquet, quel que soit l'applicationId du manifeste gabarit.
#
# La clé de signature reste hors de Git, dans $CARSTIO_KEYS_DIR (défaut :
# $HOME/.local/share/carstio-appli) ; il faut la même clé pour mettre à jour l'appli
# sans la désinstaller. Pour un essai jetable qui ne touche pas à la vraie clé :
#   HOME="$(mktemp -d)" ./construire.sh
set -euo pipefail
# Fichiers privés dès leur création (clé, mot de passe, APK intermédiaire).
umask 077
cd "$(dirname "$0")"

APP_PACKAGE=${APP_PACKAGE:-org.carstio.android}
APP_NAME=${APP_NAME:-Carstio}
BUILD_TOOLS_VERSION=${ANDROID_BUILD_TOOLS_VERSION:-37.0.0}
PLATFORM_VERSION=${ANDROID_PLATFORM_VERSION:-37.0}
PAQUET_JAVA=org.carstio.android

dire() { printf 'construire.sh : %s\n' "$*" >&2; }

if [[ ! $APP_PACKAGE =~ ^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)+$ ]]; then
    dire "APP_PACKAGE invalide : $APP_PACKAGE"
    exit 1
fi
case "$APP_NAME" in
    *\"*|*\'*|*\&*|*\<*|*\>*)
        dire "APP_NAME contient un caractère XML interdit."
        exit 1
        ;;
esac

# --- Pré-vérifications -------------------------------------------------------
erreurs=0
manque() { dire "MANQUANT : $*"; erreurs=1; }

SDK=${ANDROID_HOME:-$HOME/Android/Sdk}
if [[ ! -d $SDK ]]; then
    manque "SDK Android introuvable ($SDK) ; définir ANDROID_HOME"
fi

outils=""
if [[ -d $SDK/build-tools/$BUILD_TOOLS_VERSION ]]; then
    outils=$SDK/build-tools/$BUILD_TOOLS_VERSION
fi
if [[ -z $outils ]]; then
    manque "aucun build-tools dans $SDK/build-tools"
else
    for outil in aapt2 d8 zipalign apksigner; do
        [[ -x $outils/$outil ]] || manque "$outil absent de $outils"
    done
fi

jar=""
if [[ -f $SDK/platforms/android-$PLATFORM_VERSION/android.jar ]]; then
    jar=$SDK/platforms/android-$PLATFORM_VERSION/android.jar
fi
[[ -n $jar ]] || manque "aucun android.jar dans $SDK/platforms"

if command -v javac >/dev/null; then
    version_javac=$(javac -version 2>&1 | sed -E 's/^[^0-9]*([0-9]+).*/\1/')
    if [[ ! $version_javac =~ ^[0-9]+$ ]] || (( version_javac < 17 )); then
        manque "JDK 17+ requis pour javac (trouvé : $(javac -version 2>&1))"
    fi
else
    manque "javac absent du PATH (JDK 17+ requis)"
fi

for outil in java keytool rsvg-convert zip; do
    command -v "$outil" >/dev/null || manque "$outil absent du PATH"
done

if (( erreurs )); then
    dire "pré-vérification en échec, construction abandonnée."
    exit 1
fi

# --- Répertoires -------------------------------------------------------------
# TMPDIR peut contenir des espaces : tout est cité, y compris le gabarit de mktemp.
tmp=$(mktemp -d "${TMPDIR:-/tmp}/carstio.XXXXXXXXXX")
trap 'rm -rf "$tmp"' EXIT
cles=${CARSTIO_KEYS_DIR:-$HOME/.local/share/carstio-appli}
apk=${APK_OUTPUT:-../var/appli/carstio.apk}

mkdir -p "$tmp/res" "$tmp/classes" "$tmp/dex" "$tmp/gen" "$(dirname "$apk")" "$cles"
chmod 700 "$cles"

# --- Clé de signature --------------------------------------------------------
if [[ ! -f $cles/cle.jks ]]; then
    head -c 24 /dev/urandom | base64 > "$cles/mot-de-passe"
    # La sortie d'erreur de keytool est conservée et montrée, jamais avalée.
    if ! keytool -genkeypair -keystore "$cles/cle.jks" -storepass:file "$cles/mot-de-passe" \
            -alias carstio -keyalg RSA -keysize 3072 -validity 10000 \
            -dname "CN=$APP_NAME" 2>"$tmp/keytool.erreur"; then
        dire "keytool a échoué ; sa sortie d'erreur :"
        cat "$tmp/keytool.erreur" >&2
        exit 1
    fi
    if [[ -s $tmp/keytool.erreur ]]; then
        dire "sortie de keytool :"
        cat "$tmp/keytool.erreur" >&2
    fi
fi
chmod 600 "$cles/cle.jks" "$cles/mot-de-passe"

# --- Ressources et manifeste -------------------------------------------------
cp -r res/. "$tmp/res/"
mkdir -p "$tmp/res/drawable-xxxhdpi"
rsvg-convert -w 192 -h 192 icone.svg -o "$tmp/res/drawable-xxxhdpi/icone.png"

# Remplace les gabarits du manifeste ; échappe &, | et \ pour sed.
echapper_sed() { printf '%s' "$1" | sed -e 's/[&|\\]/\\&/g'; }
sed -e "s|__APP_PACKAGE__|$(echapper_sed "$APP_PACKAGE")|g" \
    -e "s|__APP_NAME__|$(echapper_sed "$APP_NAME")|g" \
    AndroidManifest.xml > "$tmp/AndroidManifest.xml"

"$outils/aapt2" compile --dir "$tmp/res" -o "$tmp/res.zip"
# --custom-package fixe le paquet des classes R générées (--java), indépendamment
# de l'applicationId : les sources Java n'ont jamais à changer.
"$outils/aapt2" link -o "$tmp/base.apk" \
    --manifest "$tmp/AndroidManifest.xml" \
    --custom-package "$PAQUET_JAVA" \
    --java "$tmp/gen" \
    -I "$jar" \
    "$tmp/res.zip"

# --- Compilation Java et dex -------------------------------------------------
mapfile -d '' sources < <(find "$tmp/gen" -name '*.java' -print0; printf '%s\0' MainActivity.java)
javac --release 17 -encoding UTF-8 -classpath "$jar" -d "$tmp/classes" "${sources[@]}"

# Fichiers .class cités un par un via un tableau (noms potentiellement avec espaces).
mapfile -d '' classes < <(find "$tmp/classes" -name '*.class' -print0)
"$outils/d8" --release --min-api 30 --lib "$jar" --output "$tmp/dex" "${classes[@]}"
( cd "$tmp/dex" && zip -q -j "$tmp/base.apk" classes.dex )

# --- Alignement, signature, vérifications ------------------------------------
"$outils/zipalign" -f 4 "$tmp/base.apk" "$tmp/aligne.apk"
"$outils/zipalign" -c 4 "$tmp/aligne.apk"

"$outils/apksigner" sign --ks "$cles/cle.jks" --ks-pass "file:$cles/mot-de-passe" \
    --out "$apk" "$tmp/aligne.apk"
rm -f "$apk.idsig"

"$outils/apksigner" verify --verbose --print-certs "$apk"
"$outils/aapt2" dump badging "$apk"
dire "APK prête : $apk"
