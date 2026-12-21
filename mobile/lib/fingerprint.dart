import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:device_info_plus/device_info_plus.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:local_auth/local_auth.dart';

import 'config.dart';

/// Fingerprint sign-in (server side: legacy/app-device.php).
/// The device key from the server lives only in the phone's secure storage
/// (Android Keystore / iOS Keychain) and is read only after a fingerprint.
class Fingerprint {
  Fingerprint._();

  static const _storage = FlutterSecureStorage();
  static const _keyName = 'ims_device_key';
  static const _declinedName = 'ims_fingerprint_declined';
  static final _auth = LocalAuthentication();

  /// True when the phone has a fingerprint (or face) reader with at least one finger enrolled.
  static Future<bool> available() async {
    try {
      if (!await _auth.isDeviceSupported() || !await _auth.canCheckBiometrics) return false;
      return (await _auth.getAvailableBiometrics()).isNotEmpty;
    } catch (_) {
      return false;
    }
  }

  /// Shows the system fingerprint prompt. False when cancelled or not recognised.
  static Future<bool> check(String reason) async {
    try {
      return await _auth.authenticate(localizedReason: reason, biometricOnly: true);
    } on LocalAuthException {
      return false; // cancelled, locked out after too many tries, or no finger enrolled
    } catch (_) {
      return false;
    }
  }

  static Future<bool> hasKey() async => (await _read(_keyName)) != null;

  /// The key, only after a successful fingerprint; null otherwise.
  static Future<String?> unlockKey() async {
    final key = await _read(_keyName);
    if (key == null) return null;
    return await check('Sign in to ${AppConfig.appName}') ? key : null;
  }

  static Future<void> saveKey(String key) async {
    await _storage.write(key: _keyName, value: key);
    await _storage.delete(key: _declinedName);
  }

  /// Forget the key here and tell the server to turn it off (best effort: offline is fine,
  /// unused keys expire on the server after 90 days).
  static Future<void> turnOff({bool tellServer = true}) async {
    final key = await _read(_keyName);
    await _storage.delete(key: _keyName);
    if (key == null || !tellServer) return;
    try {
      final client = HttpClient()..connectionTimeout = const Duration(seconds: 8);
      final req = await client.postUrl(Uri.parse('${AppConfig.baseUrl}/app-device'));
      req.headers.contentType = ContentType('application', 'x-www-form-urlencoded', charset: 'utf-8');
      req.write('action=forget&key=${Uri.encodeQueryComponent(key)}');
      await (await req.close()).drain<void>();
      client.close();
    } catch (_) {
      // offline: the server-side key will expire on its own
    }
  }

  static Future<bool> declined() async => (await _read(_declinedName)) == '1';
  static Future<void> setDeclined() => _storage.write(key: _declinedName, value: '1');

  /// Name shown on My Profile > Account, e.g. "TECNO KG5j".
  static Future<String> deviceName() async {
    try {
      final info = DeviceInfoPlugin();
      if (Platform.isAndroid) {
        final a = await info.androidInfo;
        final maker = a.manufacturer.trim();
        final model = a.model.trim();
        return model.toLowerCase().startsWith(maker.toLowerCase()) ? model : '$maker $model'.trim();
      }
      if (Platform.isIOS) return (await info.iosInfo).modelName;
    } catch (_) {}
    return Platform.isIOS ? 'iPhone' : 'Android phone';
  }

  /// Form body for the fingerprint sign-in POST.
  static Uint8List loginBody(String key) =>
      utf8.encode('action=login&key=${Uri.encodeQueryComponent(key)}');

  static Future<String?> _read(String name) async {
    try {
      return await _storage.read(key: name);
    } catch (_) {
      return null; // storage reset (e.g. phone lock screen removed): treat as not set up
    }
  }
}
