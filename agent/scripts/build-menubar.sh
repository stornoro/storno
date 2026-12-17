#!/bin/bash
# Builds the macOS menu bar helper (src/menubar/main.swift) as a small app bundle.
# Usage: scripts/build-menubar.sh [arm64|x64] [output.app]
#   default: the architecture of this Mac, output "build/Storno Agent Menu.app"
# Needs the Xcode command line tools (swiftc). Skipped with a message on other systems.
#
# It has to be an app of its own, not a bare executable: Finder's right-click
# entry "Semnează cu Storno" is a system service, and macOS hands a service
# call to the app whose Info.plist declares it.

set -euo pipefail
cd "$(dirname "$0")/.."

if [ "$(uname)" != "Darwin" ] || ! command -v swiftc >/dev/null 2>&1; then
  echo "build-menubar: swiftc not available here, the menu bar helper is not built"
  exit 0
fi

ARCH="${1:-$( [ "$(uname -m)" = "arm64" ] && echo arm64 || echo x64 )}"
APP="${2:-build/Storno Agent Menu.app}"
TRIPLE="$( [ "$ARCH" = "arm64" ] && echo arm64 || echo x86_64 )-apple-macos11.0"
VERSION=$(node -p "require('./package.json').version")

rm -rf "$APP"
mkdir -p "$APP/Contents/MacOS" "$APP/Contents/Resources"
cp src/icons/icon.icns "$APP/Contents/Resources/AppIcon.icns"

cat > "$APP/Contents/Info.plist" << PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>CFBundleIdentifier</key>
    <string>ro.storno.agent.menu</string>
    <key>CFBundleName</key>
    <string>Storno Agent</string>
    <key>CFBundleDisplayName</key>
    <string>Storno Agent</string>
    <key>CFBundleExecutable</key>
    <string>storno-agent-menu</string>
    <key>CFBundleIconFile</key>
    <string>AppIcon</string>
    <key>CFBundlePackageType</key>
    <string>APPL</string>
    <key>CFBundleShortVersionString</key>
    <string>${VERSION}</string>
    <key>CFBundleVersion</key>
    <string>${VERSION}</string>
    <key>LSMinimumSystemVersion</key>
    <string>11.0</string>
    <key>LSUIElement</key>
    <true/>
    <key>NSServices</key>
    <array>
        <dict>
            <key>NSMenuItem</key>
            <dict>
                <key>default</key>
                <string>Semnează cu Storno</string>
            </dict>
            <key>NSMessage</key>
            <string>signWithStorno</string>
            <key>NSPortName</key>
            <string>Storno Agent</string>
            <key>NSRequiredContext</key>
            <dict/>
            <key>NSSendFileTypes</key>
            <array>
                <string>com.adobe.pdf</string>
            </array>
        </dict>
    </array>
</dict>
</plist>
PLIST

# The icon is the Storno mark in one colour, a vector traced from the logo
# (src/icons/menubar.pdf, with menubar.svg as its editable twin). It is compiled
# into the helper.
GEN="$(mktemp -d)"
trap 'rm -rf "$GEN"' EXIT
printf 'let menuBarLogoBase64 = "%s"\n' "$(base64 < src/icons/menubar.pdf | tr -d '\n')" > "$GEN/Logo.swift"

swiftc -O -target "$TRIPLE" -o "$APP/Contents/MacOS/storno-agent-menu" src/menubar/main.swift "$GEN/Logo.swift"
# With a Developer ID identity: hardened runtime and Apple's timestamp, both needed for
# notarization, and a failure stops the build. Without one: an ad hoc signature, best effort.
if [ -n "${MACOS_SIGN_IDENTITY:-}" ]; then
  codesign --force --options runtime --timestamp --sign "$MACOS_SIGN_IDENTITY" "$APP"
else
  codesign --force --sign - "$APP" 2>/dev/null || true
fi
echo "menu bar helper built: $APP"
