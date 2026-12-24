import UIKit
import WebKit
import Capacitor

enum HeygirlConfig {
    static let appScheme = "heygirl"
    static let brandColor = UIColor(red: 0x25 / 255.0, green: 0x09 / 255.0, blue: 0x2b / 255.0, alpha: 1.0)
    static let chromeColor = UIColor(red: 0x13 / 255.0, green: 0x13 / 255.0, blue: 0x13 / 255.0, alpha: 1.0)

    static let nativeResumeJS = "(function(){try{if(typeof window.__dshOnNativeResume==='function'){window.__dshOnNativeResume();}}catch(e){}})();"

    static let pendingPaymentRefreshJS = """
    (function(){
      try {
        var path = (location.pathname || '').toLowerCase();
        if (!path.endsWith('/purchasepoints.html') && !path.endsWith('/subscriptions.html')) return;
        if (localStorage.getItem('tk_pending_order') || localStorage.getItem('vip_pending_order')) {
          location.reload();
        }
      } catch (e) {}
    })();
    """

    static func jsString(_ value: String) -> String {
        guard let data = try? JSONSerialization.data(withJSONObject: [value], options: []),
              let text = String(data: data, encoding: .utf8),
              text.count >= 2 else {
            return "\"\""
        }
        return String(text.dropFirst().dropLast())
    }

    static func bridgeSource(pending: String) -> String {
        let initial = jsString(pending)
        return """
        (function () {
          try {
            window.__dshNativePendingOAuth = \(initial);
            window.DshOAuth = {
              consumeOAuthUrl: function () {
                try {
                  var host = String(window.location.hostname || '').toLowerCase();
                  if (host !== 'heygirl.live' && host !== 'www.heygirl.live') { return ''; }
                  var value = window.__dshNativePendingOAuth || '';
                  window.__dshNativePendingOAuth = '';
                  return typeof value === 'string' ? value : '';
                } catch (e) { return ''; }
              },
              openExternal: function (url) {
                try {
                  var target = new URL(String(url), window.location.href);
                  if (target.protocol !== 'https:') { return false; }
                  var host = String(target.hostname || '').toLowerCase();
                  var allowed = host === 'accounts.google.com'
                    || host === 'discord.com'
                    || host.endsWith('.discord.com')
                    || host === 'x.com'
                    || host === 'twitter.com'
                    || host === 't.me'
                    || host === 'telegram.me';
                  if (!allowed) { return false; }
                  window.webkit.messageHandlers.dshOAuth.postMessage({ action: 'openExternal', url: target.href });
                  return true;
                } catch (e) { return false; }
              }
            };
          } catch (e) {}
        })();
        """
    }

    static func isBrandHost(_ host: String?) -> Bool {
        guard let host = host?.lowercased() else { return false }
        return host == "heygirl.live" || host == "www.heygirl.live"
    }

    static func isAllowedExternalHost(_ host: String?) -> Bool {
        guard let host = host?.lowercased() else { return false }
        return host == "accounts.google.com"
            || host == "discord.com"
            || host.hasSuffix(".discord.com")
            || host == "x.com"
            || host == "twitter.com"
            || host == "t.me"
            || host == "telegram.me"
    }

    static func isOAuthCallback(_ url: URL) -> Bool {
        return url.scheme?.lowercased() == appScheme
            && url.host?.lowercased() == "oauth"
            && url.path.hasPrefix("/callback")
    }
}

final class NativeOAuthStore {
    static let shared = NativeOAuthStore()
    private let lock = NSLock()
    private var pending: String?

    func set(_ value: String) {
        lock.lock()
        pending = value
        lock.unlock()
    }

    func take() -> String? {
        lock.lock()
        defer { lock.unlock() }
        let value = pending
        pending = nil
        return value
    }
}

final class DeepLinkCoordinator {
    static let shared = DeepLinkCoordinator()
    private weak var activeScene: UIWindowScene?

    func register(scene: UIWindowScene) {
        activeScene = scene
    }

    func acceptColdStart(_ url: URL) -> Bool {
        guard HeygirlConfig.isOAuthCallback(url) else { return false }
        NativeOAuthStore.shared.set(url.absoluteString)
        return true
    }

    @discardableResult
    func accept(_ url: URL, scene: UIWindowScene?) -> Bool {
        guard acceptColdStart(url) else { return false }
        if let scene = scene {
            register(scene: scene)
            dispatchOAuthIfPossible(scene: scene)
        }
        return true
    }

    func dispatchResume() {
        let scene = activeScene ?? UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }.first
        guard let scene = scene, let bridge = Self.findBridge(in: scene), let webView = bridge.webView else { return }
        DispatchQueue.main.async {
            if let pending = NativeOAuthStore.shared.take() {
                let js = "window.__dshNativePendingOAuth = \(HeygirlConfig.jsString(pending)); window.__dshNativeOAuth && window.__dshNativeOAuth();"
                webView.evaluateJavaScript(js, completionHandler: nil)
            }
            webView.evaluateJavaScript(HeygirlConfig.pendingPaymentRefreshJS, completionHandler: nil)
            webView.evaluateJavaScript(HeygirlConfig.nativeResumeJS, completionHandler: nil)
        }
    }

    private func dispatchOAuthIfPossible(scene: UIWindowScene) {
        guard let bridge = Self.findBridge(in: scene), let webView = bridge.webView,
              let pending = NativeOAuthStore.shared.take() else { return }
        let js = "window.__dshNativePendingOAuth = \(HeygirlConfig.jsString(pending)); window.__dshNativeOAuth && window.__dshNativeOAuth();"
        webView.evaluateJavaScript(js, completionHandler: nil)
    }

    private static func findBridge(in scene: UIWindowScene) -> HeygirlBridgeViewController? {
        for window in scene.windows {
            if let bridge = findBridge(in: window.rootViewController) { return bridge }
        }
        return nil
    }

    private static func findBridge(in controller: UIViewController?) -> HeygirlBridgeViewController? {
        guard let controller = controller else { return nil }
        if let bridge = controller as? HeygirlBridgeViewController { return bridge }
        for child in controller.children {
            if let bridge = findBridge(in: child) { return bridge }
        }
        return findBridge(in: controller.presentedViewController)
    }
}

final class HeygirlBridgeViewController: CAPBridgeViewController {
    override init(nibName nibNameOrNil: String?, bundle nibBundleOrNil: Bundle?) {
        super.init(nibName: nibNameOrNil, bundle: nibBundleOrNil)
    }

    required init?(coder: NSCoder) {
        super.init(coder: coder)
    }

    override func capacitorDidLoad() {
        super.capacitorDidLoad()
        guard let controller = webView?.configuration.userContentController else { return }
        let pending = NativeOAuthStore.shared.take() ?? ""
        let script = WKUserScript(source: HeygirlConfig.bridgeSource(pending: pending),
                                  injectionTime: .atDocumentStart,
                                  forMainFrameOnly: true)
        controller.addUserScript(script)
        controller.add(OAuthMessageHandler(owner: self), name: "dshOAuth")
    }

    fileprivate func handleOAuthMessage(_ message: WKScriptMessage) {
        guard message.name == "dshOAuth",
              message.frameInfo.isMainFrame,
              let body = message.body as? [String: Any],
              let action = body["action"] as? String,
              action == "openExternal",
              let urlString = body["url"] as? String,
              let url = URL(string: urlString),
              url.scheme?.lowercased() == "https",
              HeygirlConfig.isBrandHost(message.webView?.url?.host),
              HeygirlConfig.isAllowedExternalHost(url.host) else {
            return
        }
        DispatchQueue.main.async {
            UIApplication.shared.open(url, options: [:], completionHandler: nil)
        }
    }
}

private final class OAuthMessageHandler: NSObject, WKScriptMessageHandler {
    weak var owner: HeygirlBridgeViewController?

    init(owner: HeygirlBridgeViewController) {
        self.owner = owner
    }

    func userContentController(_ userContentController: WKUserContentController,
                               didReceive message: WKScriptMessage) {
        owner?.handleOAuthMessage(message)
    }
}

final class RootShellViewController: UIViewController {
    let bridgeController = HeygirlBridgeViewController(nibName: nil, bundle: nil)

    override func viewDidLoad() {
        super.viewDidLoad()
        // Paint the status-bar area with the web header colour so it reads as one
        // continuous top bar instead of a purple gap above the page.
        view.backgroundColor = HeygirlConfig.chromeColor
        addChild(bridgeController)
        let childView = bridgeController.view!
        childView.translatesAutoresizingMaskIntoConstraints = false
        view.addSubview(childView)
        NSLayoutConstraint.activate([
            childView.leadingAnchor.constraint(equalTo: view.safeAreaLayoutGuide.leadingAnchor),
            childView.trailingAnchor.constraint(equalTo: view.safeAreaLayoutGuide.trailingAnchor),
            childView.topAnchor.constraint(equalTo: view.safeAreaLayoutGuide.topAnchor),
            // Let the page run under the home indicator; the site CSS already
            // consumes env(safe-area-inset-bottom) for its fixed bottom bars.
            childView.bottomAnchor.constraint(equalTo: view.bottomAnchor)
        ])
        bridgeController.didMove(toParent: self)
        bridgeController.statusBarStyle = .lightContent
        setNeedsStatusBarAppearanceUpdate()
    }

    override var childForStatusBarStyle: UIViewController? {
        bridgeController
    }

    override var childForStatusBarHidden: UIViewController? {
        bridgeController
    }
}

class SceneDelegate: UIResponder, UIWindowSceneDelegate {
    var window: UIWindow?

    func scene(_ scene: UIScene, willConnectTo session: UISceneSession, options connectionOptions: UIScene.ConnectionOptions) {
        guard let windowScene = scene as? UIWindowScene else { return }

        for context in connectionOptions.urlContexts {
            _ = DeepLinkCoordinator.shared.acceptColdStart(context.url)
        }

        window = UIWindow(windowScene: windowScene)
        window?.backgroundColor = HeygirlConfig.brandColor
        window?.rootViewController = RootShellViewController()
        window?.makeKeyAndVisible()
        DeepLinkCoordinator.shared.register(scene: windowScene)

        SceneDelegateProxy.shared.scene(scene, willConnectTo: session, options: connectionOptions)
    }

    func scene(_ scene: UIScene, openURLContexts URLContexts: Set<UIOpenURLContext>) {
        for context in URLContexts {
            _ = DeepLinkCoordinator.shared.accept(context.url, scene: scene as? UIWindowScene)
        }
        SceneDelegateProxy.shared.scene(scene, openURLContexts: URLContexts)
    }

    func scene(_ scene: UIScene, continue userActivity: NSUserActivity) {
        SceneDelegateProxy.shared.scene(scene, continue: userActivity)
    }
}
