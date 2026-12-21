import 'package:material_ui/material_ui.dart';

/// Build-time settings. Point a build at another server (staging, ims-demo) with:
///   flutter run --dart-define=IMS_BASE_URL=https://staging.example.org
class AppConfig {
  AppConfig._();

  static const String appName = String.fromEnvironment('IMS_APP_NAME', defaultValue: 'IMS');

  static const String baseUrl = String.fromEnvironment(
    'IMS_BASE_URL',
    defaultValue: 'https://ims.hivecolab.com',
  );

  /// Login sends a signed-in person on to the home page for their role.
  static Uri get startUri => Uri.parse('$baseUrl/login?source=app');

  /// Added to the WebView user agent so the site can tell it is inside the app
  /// (public/js/pwa.js hides its "Install app" buttons there).
  static const String userAgentTag = 'IMSApp/1.0';

  /// Settings > General default primary colour (IMS_THEME_DEFAULTS in site-theme.php).
  static const Color brand = Color(0xFFEA580C);
}
