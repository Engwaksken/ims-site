import 'dart:convert';
import 'dart:io' show Platform;

import 'package:file_picker/file_picker.dart';
import 'package:flutter/services.dart' show SystemNavigator;
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';
import 'package:webview_flutter/webview_flutter.dart';
import 'package:webview_flutter_android/webview_flutter_android.dart';

import 'config.dart';
import 'fingerprint.dart';

/// The IMS website in a branded native shell.
/// Pages, sign-in and permissions all stay on the server; the shell adds a
/// loading bar, an offline screen, the Android back button, outside links in
/// the phone's browser, file uploads on Android, and fingerprint sign-in.
class WebShell extends StatefulWidget {
  const WebShell({super.key, required this.startUri});

  final Uri startUri;

  @override
  State<WebShell> createState() => _WebShellState();
}

class _WebShellState extends State<WebShell> {
  late final WebViewController _controller;
  int _progress = 0;
  bool _offline = false;

  // Fingerprint sign-in
  bool _fingerprintReady = false; // reader present with a finger enrolled
  bool _hasKey = false; // this phone can sign in with a fingerprint
  bool _locked = false; // fingerprint screen shown over the website
  bool _onLoginPage = false;
  bool _offered = false; // asked "use fingerprint next time?" during this run
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    _controller = WebViewController()
      ..setJavaScriptMode(JavaScriptMode.unrestricted)
      ..setBackgroundColor(Colors.white)
      ..addJavaScriptChannel('IMSAppBridge', onMessageReceived: _onBridgeMessage)
      ..setNavigationDelegate(NavigationDelegate(
        onProgress: (p) => setState(() => _progress = p),
        onPageStarted: _onPageStarted,
        onPageFinished: _onPageFinished,
        onWebResourceError: (error) {
          // Only a failed page load means "offline"; a missing image does not.
          if (error.isForMainFrame ?? true) setState(() => _offline = true);
        },
        onNavigationRequest: _onNavigationRequest,
      ));
    _setUp();
  }

  Future<void> _setUp() async {
    final ua = await _controller.getUserAgent();
    await _controller.setUserAgent('${ua ?? ''} ${AppConfig.userAgentTag}'.trim());

    final platform = _controller.platform;
    if (platform is AndroidWebViewController) {
      // <input type="file"> does nothing in an Android WebView without this.
      await platform.setOnShowFileSelector(_pickFiles);
      await platform.setMediaPlaybackRequiresUserGesture(true);
    }

    _fingerprintReady = await Fingerprint.available();
    _hasKey = _fingerprintReady && await Fingerprint.hasKey();
    if (_hasKey) {
      setState(() => _locked = true);
      await _fingerprintSignIn();
    } else {
      await _controller.loadRequest(widget.startUri);
    }
  }

  // ---- Fingerprint sign-in -------------------------------------------------

  Future<void> _fingerprintSignIn() async {
    if (_busy) return;
    setState(() => _busy = true);
    final key = await Fingerprint.unlockKey();
    if (!mounted) return;
    setState(() => _busy = false);
    if (key == null) return; // cancelled: the fingerprint screen stays, with "Use password"
    setState(() => _locked = false);
    await _controller.loadRequest(
      Uri.parse('${AppConfig.baseUrl}/app-device'),
      method: LoadRequestMethod.post,
      headers: const {'Content-Type': 'application/x-www-form-urlencoded'},
      body: Fingerprint.loginBody(key),
    );
  }

  Future<void> _usePassword() async {
    setState(() => _locked = false);
    await _controller.loadRequest(widget.startUri);
  }

  Future<void> _turnOffFingerprint() async {
    await Fingerprint.turnOff();
    setState(() {
      _hasKey = false;
      _locked = false;
    });
    await _controller.loadRequest(widget.startUri);
    _snack('Fingerprint sign-in is off on this phone.');
  }

  void _onPageStarted(String url) {
    setState(() => _offline = false);
    final uri = Uri.tryParse(url);
    // The server turned the key off (password changed, phone removed on My Profile, ...).
    if (uri != null && uri.queryParameters['app_key'] == 'invalid' && _hasKey) {
      Fingerprint.turnOff(tellServer: false);
      setState(() => _hasKey = false);
    }
  }

  void _onPageFinished(String url) {
    final uri = Uri.tryParse(url);
    final path = uri?.path ?? '';
    setState(() => _onLoginPage = path == '/login' || path == '/login.php');
    // After a password sign-in, offer fingerprint sign-in once per run.
    if (_fingerprintReady && !_hasKey && !_offered && !_onLoginPage && uri != null && _isOwnSite(uri)) {
      _controller.runJavaScript(
        "fetch('/app-device?action=status',{credentials:'include',cache:'no-store'})"
        ".then(function(r){return r.json();})"
        ".then(function(d){d.type='status';IMSAppBridge.postMessage(JSON.stringify(d));})"
        ".catch(function(){});",
      );
    }
  }

  Future<void> _onBridgeMessage(JavaScriptMessage message) async {
    Map<String, dynamic> data;
    try {
      data = jsonDecode(message.message) as Map<String, dynamic>;
    } catch (_) {
      return;
    }
    if (data['type'] == 'status' && data['signed_in'] == true && !_offered && !_hasKey) {
      _offered = true;
      if (await Fingerprint.declined()) return;
      await _offerFingerprint();
    } else if (data['type'] == 'enrol') {
      final key = data['key'];
      if (data['ok'] == true && key is String && key.isNotEmpty) {
        await Fingerprint.saveKey(key);
        setState(() => _hasKey = true);
        _snack('Fingerprint sign-in is on. Next time, just use your finger.');
      } else {
        _snack((data['error'] as String?) ?? 'Fingerprint sign-in could not be turned on.');
      }
    }
  }

  Future<void> _offerFingerprint() async {
    if (!mounted) return;
    final choice = await showModalBottomSheet<String>(
      context: context,
      showDragHandle: true,
      builder: (context) => SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(24, 0, 24, 16),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const Icon(Icons.fingerprint, size: 48, color: AppConfig.brand),
              const SizedBox(height: 12),
              Text('Sign in with your fingerprint?',
                  textAlign: TextAlign.center, style: Theme.of(context).textTheme.titleLarge),
              const SizedBox(height: 8),
              const Text(
                'Next time you open the app, use your fingerprint instead of your password and email code.',
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 20),
              FilledButton.icon(
                onPressed: () => Navigator.pop(context, 'yes'),
                icon: const Icon(Icons.fingerprint),
                label: const Text('Use fingerprint'),
              ),
              TextButton(onPressed: () => Navigator.pop(context, 'later'), child: const Text('Not now')),
              TextButton(onPressed: () => Navigator.pop(context, 'never'), child: const Text("Don't ask again")),
            ],
          ),
        ),
      ),
    );
    if (choice == 'never') {
      await Fingerprint.setDeclined();
      return;
    }
    if (choice != 'yes') return;
    // Confirm the finger before the server hands out a key.
    if (!await Fingerprint.check('Confirm your fingerprint to turn on fingerprint sign-in')) return;
    final name = jsonEncode(await Fingerprint.deviceName());
    await _controller.runJavaScript(
      "(function(){var m=document.querySelector('meta[name=\"csrf-token\"]');var t=m?m.getAttribute('content'):'';"
      "var b=new URLSearchParams();b.set('action','enrol');b.set('device_name',$name);b.set('csrf_token',t);"
      "fetch('/app-device',{method:'POST',credentials:'include',headers:{'X-CSRF-Token':t},body:b})"
      ".then(function(r){return r.json();})"
      ".then(function(d){d.type='enrol';IMSAppBridge.postMessage(JSON.stringify(d));})"
      ".catch(function(e){IMSAppBridge.postMessage(JSON.stringify({type:'enrol',ok:false,error:'Fingerprint sign-in could not be turned on: '+e}));});})();",
    );
  }

  void _snack(String text) {
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(text)));
  }

  // ---- Website plumbing ----------------------------------------------------

  bool _isOwnSite(Uri uri) => uri.host == Uri.parse(AppConfig.baseUrl).host;

  Future<NavigationDecision> _onNavigationRequest(NavigationRequest request) async {
    final uri = Uri.tryParse(request.url);
    if (uri == null) return NavigationDecision.prevent;
    if (uri.scheme == 'about' || uri.scheme == 'data' || uri.scheme == 'blob') {
      return NavigationDecision.navigate;
    }
    if ((uri.scheme == 'https' || uri.scheme == 'http') && _isOwnSite(uri)) {
      return NavigationDecision.navigate;
    }
    // mailto:, tel:, WhatsApp, Google Meet and every other website: hand to the phone.
    await launchUrl(uri, mode: LaunchMode.externalApplication);
    return NavigationDecision.prevent;
  }

  Future<List<String>> _pickFiles(FileSelectorParams params) async {
    final files = await FilePicker.pickFiles(
      type: params.acceptTypes.every((t) => t.startsWith('image/')) && params.acceptTypes.isNotEmpty
          ? FileType.image
          : FileType.any,
    );
    final uris = files.map((f) => f.uri.toString()).toList();
    return params.mode == FileSelectorMode.openMultiple ? uris : uris.take(1).toList();
  }

  Future<void> _retry() async {
    setState(() => _offline = false);
    final current = await _controller.currentUrl();
    final uri = current != null ? Uri.tryParse(current) : null;
    // A failed fingerprint POST cannot be repeated by URL: go back to the start instead.
    await _controller.loadRequest(uri == null || uri.path == '/app-device' ? widget.startUri : uri);
  }

  @override
  Widget build(BuildContext context) {
    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) async {
        if (didPop) return;
        if (!_locked && await _controller.canGoBack()) {
          await _controller.goBack();
        } else if (Platform.isAndroid) {
          await SystemNavigator.pop();
        }
      },
      child: Scaffold(
        backgroundColor: Colors.white,
        floatingActionButton: _hasKey && _onLoginPage && !_locked && !_offline
            ? FloatingActionButton.extended(
                onPressed: _fingerprintSignIn,
                backgroundColor: AppConfig.brand,
                foregroundColor: Colors.white,
                icon: const Icon(Icons.fingerprint),
                label: const Text('Use fingerprint'),
              )
            : null,
        body: SafeArea(
          child: Stack(
            children: [
              WebViewWidget(controller: _controller),
              if (_progress < 100 && !_offline && !_locked)
                LinearProgressIndicator(
                  value: _progress / 100,
                  minHeight: 3,
                  color: AppConfig.brand,
                  backgroundColor: Colors.transparent,
                ),
              if (_offline && !_locked) _OfflineView(onRetry: _retry),
              if (_locked)
                _FingerprintView(
                  busy: _busy,
                  onFingerprint: _fingerprintSignIn,
                  onPassword: _usePassword,
                  onTurnOff: _turnOffFingerprint,
                ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Shown when the app opens on a phone with fingerprint sign-in turned on.
class _FingerprintView extends StatelessWidget {
  const _FingerprintView({
    required this.busy,
    required this.onFingerprint,
    required this.onPassword,
    required this.onTurnOff,
  });

  final bool busy;
  final VoidCallback onFingerprint;
  final VoidCallback onPassword;
  final VoidCallback onTurnOff;

  @override
  Widget build(BuildContext context) {
    return ColoredBox(
      color: Colors.white,
      child: Center(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(32),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              ClipRRect(
                borderRadius: BorderRadius.circular(20),
                child: Image.asset('assets/branding/icon.png', width: 88, height: 88),
              ),
              const SizedBox(height: 20),
              Text('Welcome back', style: Theme.of(context).textTheme.headlineSmall),
              const SizedBox(height: 8),
              Text('Sign in to ${AppConfig.appName} with your fingerprint.', textAlign: TextAlign.center),
              const SizedBox(height: 28),
              IconButton.filled(
                onPressed: busy ? null : onFingerprint,
                iconSize: 56,
                style: IconButton.styleFrom(
                  backgroundColor: AppConfig.brand,
                  foregroundColor: Colors.white,
                  padding: const EdgeInsets.all(16),
                ),
                tooltip: 'Sign in with fingerprint',
                icon: const Icon(Icons.fingerprint),
              ),
              const SizedBox(height: 28),
              TextButton(onPressed: onPassword, child: const Text('Use password instead')),
              TextButton(
                onPressed: onTurnOff,
                child: const Text('Turn off fingerprint sign-in on this phone'),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _OfflineView extends StatelessWidget {
  const _OfflineView({required this.onRetry});

  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    return ColoredBox(
      color: Colors.white,
      child: Center(
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              ClipRRect(
                borderRadius: BorderRadius.circular(16),
                child: Image.asset('assets/branding/icon.png', width: 72, height: 72),
              ),
              const SizedBox(height: 16),
              Text('You are offline', style: Theme.of(context).textTheme.titleLarge),
              const SizedBox(height: 8),
              const Text(
                'Check your Wi-Fi or mobile data, then try again.',
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 20),
              FilledButton.icon(
                onPressed: onRetry,
                icon: const Icon(Icons.refresh),
                label: const Text('Try again'),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
