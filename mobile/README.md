# IMS mobile app (Flutter)

First version: the IMS website inside a branded Android/iOS app. Sign-in, pages and
permissions all stay on the server, so every web change shows up in the app at once.

What the app adds on top of the website:

- Branded launcher icon and splash screen (made from `public/images/favicon.png`)
- Loading bar, offline screen with "Try again"
- Android back button goes back a page; leaves the app on the first page
- Links to other sites, `mailto:` and `tel:` open in the phone's own apps
- File uploads (`<input type="file">`) on Android
- PDF, Excel and other files open in the phone's own app, and Print buttons open Android's print
  screen, which can also save as PDF (`FileOpener.kt`)
- `IMSApp/<version>` in the user agent (`AppConfig.version`; change it together with `pubspec.yaml`): the website hides its "Install app" buttons inside the app
- Fingerprint sign-in (`lib/fingerprint.dart`, server `legacy/app-device.php`): offered once after a
  password sign-in; the device key stays in the phone's secure storage and is released only after a
  fingerprint. Phones are listed and turned off on My Profile > Account Status; a password change,
  deactivation or 90 days unused also turns a key off.

## Run

```sh
cd mobile
flutter pub get
flutter run                                   # live site, https://ims.hivecolab.com
flutter run --dart-define=IMS_BASE_URL=https://staging.example.org   # another server
```

The server address can also be changed without a new build: a Super Admin sets **App API URL** on
Settings > Mobile App. The app reads `/app-config` when it opens and moves to the new address once
that address answers `/app-config` too. A build made with `--dart-define=IMS_BASE_URL` ignores it.
The **Android package name** set there must match `applicationId` in `android/app/build.gradle.kts`.

Android builds need the SDK licences accepted once: `flutter doctor --android-licenses`.

Test against a server on this computer (debug builds allow plain http):

```sh
adb reverse tcp:8899 tcp:8899
flutter run --dart-define=IMS_BASE_URL=http://127.0.0.1:8899
```

iOS builds need a Mac with Xcode.

## Rebranding

Replace the PNGs in `assets/branding/` (icon.png white 1024², icon-foreground.png and
splash.png transparent), then:

```sh
dart run flutter_launcher_icons
dart run flutter_native_splash:create
```

## Before a store release

- Signing: create `android/key.properties` (git-ignored) with `storeFile`, `storePassword`,
  `keyAlias` and `keyPassword` for the upload keystore. Keep a backup of both files.
- Raise `version` in `pubspec.yaml` (the number after `+` must go up with every upload).
- Google Play: `flutter build appbundle --release`
- Direct install: `flutter build apk --release --target-platform android-arm,android-arm64`
- Application id is `com.hivecolab.ims_mobile`; it cannot change after the first upload.
- iOS: set the Apple team in Xcode (needs a Mac).
- Store listings need a privacy policy URL.

## Next steps (native features)

1. Push notifications via Firebase Cloud Messaging, sent from the same queue as the
   web push alerts (`legacy/includes/web-push.php`).
2. A small JSON API with token sign-in for screens that should work natively/offline
   (approvals "waiting for your response", leave requests, attendance check-in).
3. Opening files and printing on iOS (Android only for now).
