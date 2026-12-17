#!/bin/bash
# Creates a macOS .app bundle from the pkg binary and zips it for distribution.
# Usage: ./scripts/create-macos-app.sh build/storno-agent-macos-arm64 arm64
#        ./scripts/create-macos-app.sh build/storno-agent-macos-x64 x64

set -euo pipefail

BINARY="$1"
ARCH="${2:-arm64}"
VERSION=$(node -p "require('./package.json').version")

APP_NAME="Storno Agent.app"
APP_DIR="build/${APP_NAME}"
OUTPUT_ZIP="build/storno-agent-macos-${ARCH}.zip"

# Clean previous
rm -rf "$APP_DIR" "$OUTPUT_ZIP"

# Create .app structure
mkdir -p "$APP_DIR/Contents/MacOS"
mkdir -p "$APP_DIR/Contents/Resources"

# Copy binary
cp "$BINARY" "$APP_DIR/Contents/MacOS/storno-agent"
chmod +x "$APP_DIR/Contents/MacOS/storno-agent"

# Menu bar helper: the icon shown while the agent runs, with "Semnează documente…", and the
# owner of Finder's "Semnează cu Storno". The agent looks for it in Contents/Helpers
# (src/integration/menubar.ts).
mkdir -p "$APP_DIR/Contents/Helpers"
./scripts/build-menubar.sh "$ARCH" "$APP_DIR/Contents/Helpers/Storno Agent Menu.app"

# The helper is also published on its own. The self-update replaces only the agent binary, so an
# updated agent fetches this file to get its helper (src/integration/menubar-install.ts).
HELPER_ZIP="build/storno-agent-menu-macos-${ARCH}.zip"
rm -f "$HELPER_ZIP"
if [ -d "$APP_DIR/Contents/Helpers/Storno Agent Menu.app" ]; then
  ditto -c -k --keepParent "$APP_DIR/Contents/Helpers/Storno Agent Menu.app" "$HELPER_ZIP"
fi

# Copy icon
cp src/icons/icon.icns "$APP_DIR/Contents/Resources/AppIcon.icns"

# Create Info.plist
cat > "$APP_DIR/Contents/Info.plist" << PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>CFBundleName</key>
    <string>Storno Agent</string>
    <key>CFBundleDisplayName</key>
    <string>Storno Agent</string>
    <key>CFBundleIdentifier</key>
    <string>ro.storno.agent</string>
    <key>CFBundleVersion</key>
    <string>${VERSION}</string>
    <key>CFBundleShortVersionString</key>
    <string>${VERSION}</string>
    <key>CFBundleExecutable</key>
    <string>storno-agent</string>
    <key>CFBundleIconFile</key>
    <string>AppIcon</string>
    <key>CFBundlePackageType</key>
    <string>APPL</string>
    <key>LSMinimumSystemVersion</key>
    <string>11.0</string>
    <key>LSUIElement</key>
    <true/>
    <key>NSHighResolutionCapable</key>
    <true/>
    <key>CFBundleURLTypes</key>
    <array>
        <dict>
            <key>CFBundleURLName</key>
            <string>Storno Agent Protocol</string>
            <key>CFBundleURLSchemes</key>
            <array>
                <string>storno-agent</string>
            </array>
        </dict>
    </array>
</dict>
</plist>
PLIST

# Signing. Two modes:
#
# - MACOS_SIGN_IDENTITY set to a "Developer ID Application" identity: hardened runtime, Apple's
#   timestamp, then notarization when MACOS_NOTARY_KEY_PATH (an App Store Connect API key, .p8),
#   MACOS_NOTARY_KEY_ID and MACOS_NOTARY_ISSUER are set too. The result opens without a
#   Gatekeeper warning. The helper was signed by build-menubar.sh; inner code first, the bundle last.
# - Otherwise an ad hoc seal. Without it the bundle has no _CodeSignature/CodeResources while the
#   pkg binary carries its own ad hoc signature, and Gatekeeper reports a quarantined download as
#   "Storno Agent is damaged and can't be opened". Sealed, macOS shows the regular
#   "unidentified developer" flow (right-click > Open / Open Anyway).
if command -v codesign >/dev/null 2>&1; then
  if [ -n "${MACOS_SIGN_IDENTITY:-}" ]; then
    SIGN=(codesign --force --options runtime --timestamp --entitlements scripts/entitlements.plist --sign "$MACOS_SIGN_IDENTITY")
    "${SIGN[@]}" "$APP_DIR/Contents/MacOS/storno-agent"
    "${SIGN[@]}" "$APP_DIR"
    # The bare binary is published too, for those who run it without the app.
    "${SIGN[@]}" "$BINARY"
  else
    codesign --force --deep --sign - "$APP_DIR"
  fi
  codesign --verify --deep --strict "$APP_DIR"
fi

if [ -n "${MACOS_SIGN_IDENTITY:-}" ] && [ -n "${MACOS_NOTARY_KEY_PATH:-}" ]; then
  NOTARY_ZIP="$(mktemp -d)/notarize.zip"
  ditto -c -k --keepParent "$APP_DIR" "$NOTARY_ZIP"
  echo "Notarizing (Apple usually answers within a few minutes)..." >&2
  xcrun notarytool submit "$NOTARY_ZIP" --key "$MACOS_NOTARY_KEY_PATH" --key-id "$MACOS_NOTARY_KEY_ID" \
    --issuer "$MACOS_NOTARY_ISSUER" --wait --timeout 25m
  rm -f "$NOTARY_ZIP"
  # The ticket goes inside the bundle, so the first launch needs no network. Stapling fails when
  # Apple did not accept the submission, which stops the build.
  xcrun stapler staple "$APP_DIR"
  xcrun stapler validate "$APP_DIR"
fi

# Zip the .app bundle with ditto so the signature seal and symlinks survive.
if command -v ditto >/dev/null 2>&1; then
  ditto -c -k --keepParent "$APP_DIR" "$OUTPUT_ZIP"
else
  (cd build && zip -r -y "$(basename "$OUTPUT_ZIP")" "$(basename "$APP_DIR")")
fi

# Clean up .app directory
rm -rf "$APP_DIR"

echo "Created ${OUTPUT_ZIP} (v${VERSION})"
