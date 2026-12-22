import 'dart:convert';
import 'dart:io';

import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:workmanager/workmanager.dart';

import 'config.dart';

/// Pop-up notifications on the phone (server side: legacy/notification-feed.php).
/// Turned on from My Profile > Notifications inside the app. The phone keeps a pop-up key
/// (it can only read notification titles, never sign in) and Android checks the feed about
/// every 15 minutes in the background, even when the app is closed. While the app is open
/// the website's own on-screen pop-ups (public/js/notify-popup.js) show instead.
class Popups {
  Popups._();

  static const _storage = FlutterSecureStorage();
  static const _tokenKey = 'ims_popup_token';
  static const _lastKey = 'ims_popup_last_id';
  static const _baseKey = 'ims_api_base_url';
  static const _task = 'ims-notification-check';
  static final _plugin = FlutterLocalNotificationsPlugin();

  static const _channel = AndroidNotificationDetails(
    'ims_notifications',
    'Notifications',
    channelDescription: 'New notifications from Hive IMS',
    importance: Importance.high,
    priority: Priority.high,
  );

  /// Set up the notification plugin. [onOpen] gets the page of a tapped pop-up.
  static Future<void> init(void Function(String url) onOpen) async {
    await _plugin.initialize(
      settings: const InitializationSettings(android: AndroidInitializationSettings('@mipmap/ic_launcher')),
      onDidReceiveNotificationResponse: (r) {
        final url = r.payload;
        if (url != null && url.isNotEmpty) onOpen(url);
      },
    );
    await Workmanager().initialize(backgroundCheck);
  }

  /// The page of the pop-up that opened the app, if any.
  static Future<String?> launchUrl() async {
    final d = await _plugin.getNotificationAppLaunchDetails();
    if (d == null || !d.didNotificationLaunchApp) return null;
    final url = d.notificationResponse?.payload;
    return (url == null || url.isEmpty) ? null : url;
  }

  static Future<bool> enabled() async => (await _read(_tokenKey)) != null;

  /// Ask Android for permission to show notifications (Android 13+; older phones always allow).
  static Future<bool> askPermission() async {
    final android = _plugin.resolvePlatformSpecificImplementation<AndroidFlutterLocalNotificationsPlugin>();
    return await android?.requestNotificationsPermission() ?? true;
  }

  /// Keep the pop-up key from the server and start the background check.
  static Future<void> turnOn(String token, int latestId) async {
    await _storage.write(key: _tokenKey, value: token);
    await _storage.write(key: _lastKey, value: '$latestId');
    await _storage.write(key: _baseKey, value: AppConfig.baseUrl);
    await Workmanager().registerPeriodicTask(
      _task,
      _task,
      frequency: const Duration(minutes: 15),
      constraints: Constraints(networkType: NetworkType.connected),
      existingWorkPolicy: ExistingPeriodicWorkPolicy.update,
    );
  }

  /// Stop the background check and tell the server (best effort).
  static Future<void> turnOff() async {
    final token = await _read(_tokenKey);
    await Workmanager().cancelByUniqueName(_task);
    await _storage.delete(key: _tokenKey);
    if (token != null) await _post({'action': 'app_off', 'token': token});
  }

  /// One check of the feed: show each new pop-up. Runs in the background isolate.
  static Future<bool> checkNow() async {
    final token = await _read(_tokenKey);
    if (token == null) return true;
    final after = int.tryParse(await _read(_lastKey) ?? '') ?? 0;
    final data = await _post({'action': 'poll', 'token': token, 'after': '$after'});
    if (data == null) return false; // offline: Android tries again later
    if (data['ok'] != true) {
      // The key was turned off (password change, removed on My Profile): stop checking.
      await Workmanager().cancelByUniqueName(_task);
      await _storage.delete(key: _tokenKey);
      return true;
    }
    var last = after;
    final latest = (data['latest_id'] as num?)?.toInt() ?? 0;
    for (final item in (data['items'] as List? ?? const [])) {
      if (item is! Map) continue;
      final id = (item['id'] as num?)?.toInt() ?? 0;
      await _plugin.show(
        id: id,
        title: '${item['title'] ?? 'Notification'}',
        body: '${item['message'] ?? ''}',
        notificationDetails: const NotificationDetails(android: _channel),
        payload: '${item['url'] ?? 'notifications'}',
      );
      if (id > last) last = id;
    }
    if (latest > last) last = latest;
    await _storage.write(key: _lastKey, value: '$last');
    return true;
  }

  static Future<Map<String, dynamic>?> _post(Map<String, String> fields) async {
    final base = (await _read(_baseKey)) ?? AppConfig.baseUrl;
    final client = HttpClient()..connectionTimeout = const Duration(seconds: 10);
    try {
      final req = await client.postUrl(Uri.parse('$base/notification-feed'));
      req.headers.contentType = ContentType('application', 'x-www-form-urlencoded', charset: 'utf-8');
      req.write(fields.entries.map((e) => '${e.key}=${Uri.encodeQueryComponent(e.value)}').join('&'));
      final res = await req.close().timeout(const Duration(seconds: 20));
      final body = await res.transform(utf8.decoder).join();
      final data = jsonDecode(body);
      return data is Map<String, dynamic> ? data : null;
    } catch (_) {
      return null;
    } finally {
      client.close(force: true);
    }
  }

  static Future<String?> _read(String key) async {
    try {
      return await _storage.read(key: key);
    } catch (_) {
      return null;
    }
  }
}

/// Android runs this in the background about every 15 minutes.
@pragma('vm:entry-point')
void backgroundCheck() {
  Workmanager().executeTask((task, inputData) async {
    try {
      await Popups._plugin.initialize(
        settings: const InitializationSettings(android: AndroidInitializationSettings('@mipmap/ic_launcher')),
      );
      return await Popups.checkNow();
    } catch (_) {
      return false;
    }
  });
}
