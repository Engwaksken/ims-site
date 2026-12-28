import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:material_ui/material_ui.dart';

import 'startup.dart';

/// App settings. The server address can be changed without a new build:
/// a Super Admin sets "App API URL" on Settings > Mobile App, the website serves
/// it at /app-config, and the app moves there once the new address answers.
///
/// Build-time override (always wins, for testing a staging or local server):
///   flutter run --dart-define=IMS_BASE_URL=https://staging.example.org
class AppConfig {
  AppConfig._();

  static const String appName = String.fromEnvironment('IMS_APP_NAME', defaultValue: 'Hive IMS');

  static const String defaultBaseUrl = String.fromEnvironment(
    'IMS_BASE_URL',
    defaultValue: 'https://ims.hivecolab.com',
  );

  /// True when the build names a server, which then never follows /app-config.
  static const bool baseUrlPinned = bool.hasEnvironment('IMS_BASE_URL');

  /// The server in use: the last one /app-config pointed to, else [defaultBaseUrl].
  static String baseUrl = defaultBaseUrl;

  /// Login sends a signed-in person on to the home page for their role.
  static Uri get startUri => Uri.parse('$baseUrl/login?source=app');

  /// Same as "version" in pubspec.yaml (without the build number); test/widget_test.dart checks it.
  static const String version = '1.0.9';

  /// Added to the WebView user agent so the site can tell it is inside the app
  /// (public/js/pwa.js hides its "Install app" buttons there) and which version it is
  /// (Activity Log > Mobile app). Apps before 1.0.9 always sent 1.0.
  static const String userAgentTag = 'IMSApp/$version';

  /// Settings > General default primary colour (IMS_THEME_DEFAULTS in site-theme.php).
  static const Color brand = Color(0xFFEA580C);

  static const _storage = FlutterSecureStorage();
  static const _baseKey = 'ims_api_base_url';

  /// Call once before the app starts. Uses the saved server at once, then checks
  /// /app-config for a new one, waiting at most [wait] so a slow network never
  /// holds up opening the app (a late answer is saved for the next start).
  static Future<void> load({Duration wait = const Duration(seconds: 3)}) async {
    if (baseUrlPinned) return;
    final saved = cleanBaseUrl(await withLimit<String?>(_storage.read(key: _baseKey), null) ?? '');
    if (saved != null) baseUrl = saved;
    final refresh = _refresh();
    try {
      await refresh.timeout(wait);
    } on TimeoutException {
      unawaited(refresh); // finishes in the background
    } catch (_) {}
  }

  static Future<void> _refresh() async {
    final config = await _fetchConfig(baseUrl);
    final next = cleanBaseUrl((config?['api_base_url'] as String?) ?? '');
    if (next == null || next == baseUrl) return;
    // Only move to a server that is really there and serving this app.
    if (await _fetchConfig(next) == null) return;
    baseUrl = next;
    try {
      await _storage.write(key: _baseKey, value: next);
    } catch (_) {}
  }

  static Future<Map<String, dynamic>?> _fetchConfig(String base) async {
    final client = HttpClient()..connectionTimeout = const Duration(seconds: 5);
    try {
      final req = await client.getUrl(Uri.parse('$base/app-config'));
      req.headers.set(HttpHeaders.acceptHeader, 'application/json');
      final res = await req.close().timeout(const Duration(seconds: 8));
      if (res.statusCode != 200) return null;
      final body = await res.transform(utf8.decoder).join();
      final data = jsonDecode(body);
      return data is Map<String, dynamic> ? data : null;
    } catch (_) {
      return null;
    } finally {
      client.close(force: true);
    }
  }

  /// "https://host[:port]" with no path, or null. Same rule as ims_app_clean_api_url() on the server.
  static String? cleanBaseUrl(String value) {
    final uri = Uri.tryParse(value.trim().replaceAll(RegExp(r'/+$'), ''));
    if (uri == null || uri.scheme != 'https' || uri.host.isEmpty) return null;
    if (uri.path.isNotEmpty || uri.hasQuery || uri.hasFragment || uri.userInfo.isNotEmpty) return null;
    return uri.hasPort ? 'https://${uri.host}:${uri.port}' : 'https://${uri.host}';
  }
}
