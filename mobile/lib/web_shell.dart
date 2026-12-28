import 'dart:convert';
import 'dart:io' show Platform;

import 'package:file_picker/file_picker.dart';
import 'package:flutter/services.dart' show MethodChannel, SystemNavigator;
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';
import 'package:webview_flutter/webview_flutter.dart';
import 'package:webview_flutter_android/webview_flutter_android.dart';

import 'back_script.dart';
import 'config.dart';
import 'file_types.dart';
import 'fingerprint.dart';
import 'load_failure.dart';
import 'popups.dart';
import 'startup.dart';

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
  /// Reports and other files (android FileOpener.kt): Android's WebView cannot show a PDF,
  /// so files are downloaded with the signed-in session and opened in the phone's own app.
  static const _files = MethodChannel('ims/files');

  late final WebViewController _controller;
  int _progress = 0;
  bool _offline = false;
  late final _loadFailure = LoadFailure((offline) {
    if (mounted && _offline != offline) setState(() => _offline = offline);
  });

  // Fingerprint sign-in
  bool _fingerprintReady = false; // reader present with a finger enrolled
  bool _hasKey = false; // this phone can sign in with a fingerprint
  bool _locked = false; // fingerprint screen shown over the website
  bool _onLoginPage = false;
  bool _offered = false; // asked "use fingerprint next time?" during this run
  bool _busy = false;

  // Pop-up notifications on this phone (popups.dart)
  bool _popups = false;
  String? _pendingUrl; // page of a tapped pop-up, opened once signed in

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
          if (error.isForMainFrame ?? true) _loadFailure.failed();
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
      // After setNavigationDelegate: this replaces the plugin's own download handling,
      // which only loads the file's address again and never opens it.
      _files.setMethodCallHandler((call) async {
        if (!mounted) return;
        setState(() => _progress = 100); // the page itself is not changing
        if (call.method == 'opening') {
          _loadFailure.fileOpening();
          return;
        }
        _snack('${call.arguments}');
      });
      await _files.invokeMethod<void>('attach', platform.webViewIdentifier);
    }

    // Each step has a time limit: without its answer that feature is off for this run,
    // and the sign-in page still opens.
    if (await withLimit(Popups.init(_openFromPopup).then((_) => true), false)) {
      _popups = await withLimit(Popups.enabled(), false);
      _pendingUrl = await withLimit<String?>(Popups.launchUrl(), null);
    }

    _fingerprintReady = await withLimit(Fingerprint.available(), false);
    _hasKey = _fingerprintReady && await withLimit(Fingerprint.hasKey(), false, const Duration(seconds: 5));
    if (!mounted) return;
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
    _loadFailure.clear();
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
    if (uri != null && _isOwnSite(uri)) {
      // Tell the page what this phone can do (My Profile shows phone-only buttons from it).
      _controller.runJavaScript(
        'window.IMSApp=${jsonEncode({'fingerprintAvailable': _fingerprintReady, 'fingerprint': _hasKey, 'popups': _popups})};'
        "document.dispatchEvent(new Event('imsapp'));",
      );
      if (Platform.isAndroid) _controller.runJavaScript(_filesScript);
      // Opened from a pop-up: go to its page once past the sign-in pages.
      final pending = _pendingUrl;
      if (pending != null && !_onLoginPage && path != '/verify' && path != '/app-device') {
        _pendingUrl = null;
        _controller.loadRequest(_resolve(pending));
        return;
      }
    }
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
    } else if (data['type'] == 'print') {
      await _files.invokeMethod<void>('print');
    } else if (data['type'] == 'enable-fingerprint') {
      await _enrolFingerprint();
    } else if (data['type'] == 'disable-fingerprint') {
      await Fingerprint.turnOff();
      setState(() => _hasKey = false);
      _snack('Fingerprint sign-in is off on this phone.');
      await _controller.reload();
    } else if (data['type'] == 'enable-popups') {
      await _enablePopups();
    } else if (data['type'] == 'disable-popups') {
      await Popups.turnOff();
      setState(() => _popups = false);
      _snack('Pop-ups are off on this phone.');
      await _controller.reload();
    } else if (data['type'] == 'popups-key') {
      final token = data['token'];
      if (data['ok'] == true && token is String && token.isNotEmpty) {
        await Popups.turnOn(token, (data['latest_id'] as num?)?.toInt() ?? 0);
        setState(() => _popups = true);
        _snack('Pop-ups are on. New notifications will show on this phone.');
        await _controller.reload();
      } else {
        _snack((data['error'] as String?) ?? 'Pop-ups could not be turned on.');
      }
    } else if (data['type'] == 'enrol') {
      final key = data['key'];
      if (data['ok'] == true && key is String && key.isNotEmpty) {
        await Fingerprint.saveKey(key);
        setState(() => _hasKey = true);
        _snack('Fingerprint sign-in is on. Next time, just use your finger.');
        await _controller.reload(); // My Profile lists this phone now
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
      isScrollControlled: true, // as tall as it needs: phone on its side, large text
      builder: (context) => SafeArea(
        child: SingleChildScrollView(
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
    await _enrolFingerprint();
  }

  /// Fingerprint check, then ask the server (with this page's session) for a device key.
  Future<void> _enrolFingerprint() async {
    if (!_fingerprintReady) {
      _snack('Add a fingerprint in the phone settings first.');
      return;
    }
    // Confirm the finger before the server hands out a key.
    if (!await Fingerprint.check('Confirm your fingerprint to turn on fingerprint sign-in')) return;
    await _postFromPage('/app-device', 'enrol', 'enrol', await Fingerprint.deviceName(),
        'Fingerprint sign-in could not be turned on');
  }

  Future<void> _enablePopups() async {
    if (!await Popups.askPermission()) {
      _snack('Allow notifications for this app in the phone settings, then try again.');
      return;
    }
    await _postFromPage('/notification-feed', 'app_on', 'popups-key', await Fingerprint.deviceName(),
        'Pop-ups could not be turned on');
  }

  /// POST from inside the page (so the request carries the signed-in session and CSRF token);
  /// the JSON answer comes back through IMSAppBridge as {type: [reply], ...}.
  Future<void> _postFromPage(String path, String action, String reply, String deviceName, String failText) {
    final args = jsonEncode({'path': path, 'action': action, 'reply': reply, 'name': deviceName, 'fail': failText});
    return _controller.runJavaScript(
      "(function(a){var m=document.querySelector('meta[name=\"csrf-token\"]');var t=m?m.getAttribute('content'):'';"
      "var b=new URLSearchParams();b.set('action',a.action);b.set('device_name',a.name);b.set('csrf_token',t);"
      "fetch(a.path,{method:'POST',credentials:'include',headers:{'X-CSRF-Token':t},body:b})"
      ".then(function(r){return r.json();})"
      ".then(function(d){d.type=a.reply;IMSAppBridge.postMessage(JSON.stringify(d));})"
      ".catch(function(e){IMSAppBridge.postMessage(JSON.stringify({type:a.reply,ok:false,error:a.fail+': '+e}));});})($args);",
    );
  }

  /// A tapped pop-up while the app is running: open its page.
  void _openFromPopup(String url) {
    if (_locked) {
      _pendingUrl = url; // after the fingerprint
      return;
    }
    _controller.loadRequest(_resolve(url));
  }

  Uri _resolve(String url) {
    final u = Uri.tryParse(url);
    if (u != null && u.hasScheme) return _isOwnSite(u) ? u : Uri.parse('${AppConfig.baseUrl}/notifications');
    return Uri.parse('${AppConfig.baseUrl}/${url.replaceFirst(RegExp(r'^/+'), '')}');
  }

  void _snack(String text) {
    if (!mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(text)));
  }

  /// Two things the WebView lacks: window.print() (the Print / Save as PDF buttons), and the
  /// fields of a form whose answer is a file. The fields stay in the page; FileOpener.kt reads
  /// them only when a download starts. Forms with a password or an upload are left out.
  static const _filesScript = '''
(function(){
  if (window.__imsFiles) return;
  window.__imsFiles = true;
  window.print = function(){ IMSAppBridge.postMessage(JSON.stringify({type: 'print'})); };
  window.addEventListener('submit', function(e){
    window.__imsPost = null;
    var f = e.target;
    if (e.defaultPrevented || (f.method || '').toLowerCase() !== 'post') return;
    if (f.querySelector('input[type=password],input[type=file]')) return;
    var b = new URLSearchParams();
    new FormData(f).forEach(function(v, k){ b.append(k, v); });
    var s = e.submitter;
    if (s && s.name) b.append(s.name, s.value);
    var to = (s && s.getAttribute('formaction')) || f.getAttribute('action') || location.href;
    window.__imsPost = {url: new URL(to, document.baseURI).href.split('#')[0], body: b.toString(), at: Date.now()};
  });
})();''';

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
    final extensions = chooserExtensions(params.acceptTypes);
    final files = await FilePicker.pickFiles(
      type: extensions != null
          ? FileType.custom
          : params.acceptTypes.every((t) => t.startsWith('image/')) && params.acceptTypes.isNotEmpty
              ? FileType.image
              : FileType.any,
      allowedExtensions: extensions,
    );
    final uris = files.map((f) => f.uri.toString()).toList();
    return params.mode == FileSelectorMode.openMultiple ? uris : uris.take(1).toList();
  }

  /// Back closes an open menu or pop-up window before it leaves the page.
  Future<bool> _closeOpenLayer() async {
    try {
      final closed = await _controller
          .runJavaScriptReturningResult(closeOpenLayerScript)
          .timeout(const Duration(milliseconds: 500));
      return '$closed' == 'true';
    } catch (_) {
      return false; // page still loading or not answering: go back as usual
    }
  }

  Future<void> _retry() async {
    _loadFailure.clear();
    final current = await _controller.currentUrl();
    final uri = current != null ? Uri.tryParse(current) : null;
    // A failed fingerprint POST cannot be repeated by URL: go back to the start instead.
    await _controller.loadRequest(uri == null || uri.path == '/app-device' ? widget.startUri : uri);
  }

  @override
  void dispose() {
    _loadFailure.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) async {
        if (didPop) return;
        if (!_locked && !_offline && await _closeOpenLayer()) return;
        if (!_locked && await _controller.canGoBack()) {
          await _controller.goBack();
        } else if (Platform.isAndroid) {
          await SystemNavigator.pop();
        }
      },
      child: Scaffold(
        backgroundColor: Colors.white,
        // Left: the website's accessibility button sits bottom right.
        floatingActionButtonLocation: FloatingActionButtonLocation.startFloat,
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
              if (_offline && !_locked) OfflineView(onRetry: _retry),
              if (_locked)
                FingerprintView(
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
class FingerprintView extends StatelessWidget {
  const FingerprintView({
    super.key,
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

class OfflineView extends StatelessWidget {
  const OfflineView({super.key, required this.onRetry});

  final VoidCallback onRetry;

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
