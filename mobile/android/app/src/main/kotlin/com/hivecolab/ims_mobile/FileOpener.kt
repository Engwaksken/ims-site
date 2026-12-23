package com.hivecolab.ims_mobile

import android.app.Activity
import android.content.ActivityNotFoundException
import android.content.Context
import android.content.Intent
import android.print.PrintAttributes
import android.print.PrintManager
import android.webkit.CookieManager
import android.webkit.MimeTypeMap
import android.webkit.URLUtil
import android.webkit.WebView
import androidx.core.content.FileProvider
import io.flutter.embedding.engine.FlutterEngine
import io.flutter.plugin.common.MethodChannel
import io.flutter.plugins.webviewflutter.WebViewFlutterAndroidExternalApi
import org.json.JSONObject
import org.json.JSONTokener
import java.io.File
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL
import java.net.URLDecoder
import java.util.concurrent.Executors

/**
 * Opens files the website sends (PDF reports, Excel exports, attachments). Android's WebView
 * cannot show them, so the file is downloaded with the page's own session cookie into the app's
 * private cache and handed to the phone's PDF/Excel app. Also gives the pages a print screen.
 */
class FileOpener(private val activity: Activity, private val engine: FlutterEngine) {
    private val channel = MethodChannel(engine.dartExecutor.binaryMessenger, "ims/files")
    private val worker = Executors.newSingleThreadExecutor()
    private val folder = File(activity.cacheDir, "opened")
    private var webView: WebView? = null
    private var busyUrl: String? = null

    private class Form(val url: String, val body: String)
    private class Failure(message: String) : IOException(message)

    fun start() {
        channel.setMethodCallHandler { call, result ->
            when (call.method) {
                "attach" -> {
                    attach((call.arguments as Number).toLong())
                    result.success(null)
                }
                "print" -> {
                    print()
                    result.success(null)
                }
                else -> result.notImplemented()
            }
        }
    }

    @Suppress("DEPRECATION") // the replacement needs a plugin binding, which an activity does not have
    private fun attach(id: Long) {
        val view = WebViewFlutterAndroidExternalApi.getWebView(engine, id) ?: return
        webView = view
        worker.execute { removeOldFiles() }
        view.setDownloadListener { url, userAgent, disposition, mime, _ ->
            channel.invokeMethod("opening", null) // the page load ended for a file: not offline
            if (!URLUtil.isNetworkUrl(url)) {
                say("This file cannot be opened in the app. Please use the website in a browser.")
            } else if (busyUrl != url) { // a second tap while the same file is on its way
                busyUrl = url
                say("Opening file...")
                lastForm(view, url) { form ->
                    val referer = view.url
                    worker.execute { fetchAndOpen(url, userAgent, disposition, mime, referer, form) }
                }
            }
        }
    }

    /** The form just sent from the page, when its answer is this file (see _filesScript in web_shell.dart). */
    private fun lastForm(view: WebView, url: String, then: (Form?) -> Unit) {
        val script = "(function(){var p=window.__imsPost;window.__imsPost=null;" +
            "return p&&Date.now()-p.at<300000?JSON.stringify(p):null;})()"
        view.evaluateJavascript(script) { value ->
            val form = try {
                val text = JSONTokener(value).nextValue() as? String
                text?.let { JSONObject(it) }?.let { Form(it.getString("url"), it.getString("body")) }
            } catch (_: Exception) {
                null
            }
            then(form?.takeIf { it.url == url.substringBefore('#') })
        }
    }

    private fun fetchAndOpen(
        url: String, userAgent: String?, disposition: String?, mime: String?, referer: String?, form: Form?,
    ) {
        try {
            val connection = connect(url, userAgent, referer, form)
            try {
                val type = (connection.contentType ?: mime ?: "").substringBefore(';').trim().lowercase()
                val expected = (mime ?: "").substringBefore(';').trim().lowercase()
                // A web page instead of the file: signed out meanwhile, or the site refused.
                if (type == "text/html" && expected != "text/html") {
                    throw Failure("The file could not be opened. Refresh the page and try again.")
                }
                val name = fileName(
                    url, connection.getHeaderField("Content-Disposition") ?: disposition, type,
                ).replace(Regex("[^\\p{L}\\p{N}._ ()-]"), "_").takeLast(120)
                // Own folder for each file, so one still open in another app is not overwritten.
                val target = File(File(folder, System.currentTimeMillis().toString()).apply { mkdirs() }, name)
                connection.inputStream.use { input -> target.outputStream().use { input.copyTo(it) } }
                val fromName = MimeTypeMap.getSingleton()
                    .getMimeTypeFromExtension(target.extension.lowercase())
                val openAs = fromName ?: type.ifEmpty { "application/octet-stream" }
                activity.runOnUiThread { open(target, openAs) }
            } finally {
                connection.disconnect()
            }
        } catch (e: Failure) {
            say(e.message!!)
        } catch (_: Exception) {
            say("The file could not be downloaded. Check your internet and try again.")
        } finally {
            activity.runOnUiThread { busyUrl = null }
        }
    }

    /**
     * The name the website gave the file. Android's own guess only reads it for "attachment" files
     * and names the rest after the page, so a report would open as "report-process.php".
     */
    private fun fileName(url: String, disposition: String?, type: String): String {
        val given = disposition?.let { d ->
            Regex("filename\\*\\s*=\\s*UTF-8''([^;]+)", RegexOption.IGNORE_CASE).find(d)?.let {
                try {
                    URLDecoder.decode(it.groupValues[1].trim().replace("+", "%2B"), "UTF-8")
                } catch (_: IllegalArgumentException) {
                    null
                }
            } ?: Regex("filename\\s*=\\s*(?:\"([^\"]*)\"|([^;]+))", RegexOption.IGNORE_CASE).find(d)?.let {
                it.groupValues[1].ifEmpty { it.groupValues[2] }.trim()
            }
        }
        val name = given?.ifBlank { null } ?: URLUtil.guessFileName(url, disposition, type)
        val extension = MimeTypeMap.getSingleton().getExtensionFromMimeType(type) ?: return name
        val current = name.substringAfterLast('.', "").lowercase()
        return if (current == "" || current == "php") "${name.substringBeforeLast('.')}.$extension" else name
    }

    /** Follows redirects itself, so each address only ever gets its own cookies. */
    private fun connect(url: String, userAgent: String?, referer: String?, form: Form?): HttpURLConnection {
        var address = URL(url)
        var body = form?.body
        repeat(6) {
            val c = address.openConnection() as HttpURLConnection
            c.instanceFollowRedirects = false
            c.connectTimeout = 20_000
            c.readTimeout = 120_000 // big reports take a while to make
            CookieManager.getInstance().getCookie(address.toString())?.let { c.setRequestProperty("Cookie", it) }
            userAgent?.let { c.setRequestProperty("User-Agent", it) }
            if (referer != null && sameSite(URL(referer), address)) c.setRequestProperty("Referer", referer)
            body?.let {
                c.requestMethod = "POST"
                c.doOutput = true
                c.setRequestProperty("Content-Type", "application/x-www-form-urlencoded")
                c.outputStream.use { out -> out.write(it.toByteArray()) }
            }
            when (val code = c.responseCode) {
                in 200..299 -> return c
                301, 302, 303, 307, 308 -> {
                    val next = c.getHeaderField("Location")
                    c.disconnect()
                    if (next == null) throw Failure("The file could not be opened (error $code).")
                    val to = URL(address, next)
                    if (to.protocol != address.protocol && to.protocol != "https") {
                        throw Failure("The file could not be opened (error $code).")
                    }
                    if (code < 307 || !sameSite(address, to)) body = null
                    address = to
                }
                else -> {
                    c.disconnect()
                    throw Failure("The file could not be opened (error $code).")
                }
            }
        }
        throw Failure("The file could not be opened. Refresh the page and try again.")
    }

    private fun sameSite(a: URL, b: URL) = a.protocol == b.protocol && a.authority == b.authority

    private fun open(file: File, mime: String) {
        if (activity.isFinishing || activity.isDestroyed) return
        val uri = FileProvider.getUriForFile(activity, "${activity.packageName}.files", file)
        try {
            activity.startActivity(
                Intent(Intent.ACTION_VIEW)
                    .setDataAndType(uri, mime)
                    .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION),
            )
        } catch (_: ActivityNotFoundException) {
            say("No app on this phone can open ${file.name}. Install a PDF or Office app, then try again.")
        }
    }

    private fun print() {
        val view = webView ?: return
        val name = view.title?.ifBlank { null } ?: "Hive IMS"
        val manager = activity.getSystemService(Context.PRINT_SERVICE) as? PrintManager
        if (manager == null) {
            say("Printing is not available on this phone.")
            return
        }
        manager.print(name, view.createPrintDocumentAdapter(name), PrintAttributes.Builder().build())
    }

    private fun removeOldFiles() {
        val dayAgo = System.currentTimeMillis() - 24 * 60 * 60 * 1000L
        folder.listFiles()?.filter { it.lastModified() < dayAgo }?.forEach { it.deleteRecursively() }
    }

    /** Short message at the bottom of the app. */
    private fun say(text: String) = activity.runOnUiThread { channel.invokeMethod("message", text) }
}
