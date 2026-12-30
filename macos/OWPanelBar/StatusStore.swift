import AppKit
import ServiceManagement
import SwiftUI
import UserNotifications

/// Settings, the last answer of the panel and the timer.
@MainActor
final class StatusStore: ObservableObject {
    static let intervals = [1, 5, 15]

    @Published private(set) var status: PanelStatus?
    @Published private(set) var error: StatusError?
    @Published private(set) var updatedAt: Date?
    @Published private(set) var isLoading = false
    @Published private(set) var address: String
    @Published private(set) var hasToken: Bool

    @Published var interval: Int {
        didSet { defaults.set(interval, forKey: "interval"); restart() }
    }

    @Published var notifies: Bool {
        didSet {
            defaults.set(notifies, forKey: "notifies")
            if notifies { UNUserNotificationCenter.current().requestAuthorization(options: [.alert, .sound]) { _, _ in } }
        }
    }

    private let defaults: UserDefaults
    private let tokens: TokenStore
    private var timer: Task<Void, Never>?
    private var wake: NSObjectProtocol?

    init(defaults: UserDefaults = .standard, tokens: TokenStore = TokenStore(), polls: Bool = !StatusStore.isTesting && !StatusStore.isPreview) {
        self.defaults = defaults
        self.tokens = tokens
        address = defaults.string(forKey: "address") ?? ""
        let saved = defaults.integer(forKey: "interval")
        interval = Self.intervals.contains(saved) ? saved : 1
        notifies = defaults.bool(forKey: "notifies")
        hasToken = polls && tokens.read() != nil
        guard polls else { return }
        restart()
        wake = NSWorkspace.shared.notificationCenter.addObserver(forName: NSWorkspace.didWakeNotification, object: nil, queue: .main) { [weak self] _ in
            Task { @MainActor in self?.restart() }
        }
    }

    /// The tests run inside the app; it must not ask a real panel then.
    nonisolated static var isTesting: Bool {
        ProcessInfo.processInfo.environment["XCTestConfigurationFilePath"] != nil
    }

    nonisolated static var isPreview: Bool {
        ProcessInfo.processInfo.environment["XCODE_RUNNING_FOR_PREVIEWS"] == "1"
    }

    var isConfigured: Bool { StatusClient.normalize(address) != nil && hasToken }

    /// An old answer is no proof that all is well: without a fresh one the
    /// state is unknown.
    var level: StatusLevel {
        guard error == nil, let status else { return .unknown }
        return StatusLevel(rawValue: status.state) ?? .unknown
    }

    var problemCount: Int {
        guard error == nil, let status else { return 0 }
        return max(status.alerts.count, status.servers.filter(\.isOffline).count)
    }

    /// Checks the connection first and only keeps what works. An empty
    /// token keeps the present one, but only for the same panel.
    func save(address input: String, token input2: String) async -> StatusError? {
        guard let base = StatusClient.normalize(input) else { return .invalidAddress }
        let entered = input2.trimmingCharacters(in: .whitespacesAndNewlines)
        let present = StatusClient.normalize(address) == base ? tokens.read() : nil
        guard let token = entered.isEmpty ? present : entered else { return .unauthorized }
        do {
            let answer = try await StatusClient(base: base, token: token).fetch()
            timer?.cancel()
            tokens.write(token)
            address = base.absoluteString
            defaults.set(address, forKey: "address")
            hasToken = true
            status = nil
            show(answer)
            restart(immediately: false)
            return nil
        } catch {
            return error as? StatusError ?? .unreachable
        }
    }

    func disconnect() {
        timer?.cancel()
        tokens.write(nil)
        defaults.removeObject(forKey: "address")
        (address, hasToken, status, error, updatedAt) = ("", false, nil, nil, nil)
    }

    func refresh() async {
        guard !isLoading, let base = StatusClient.normalize(address), let token = tokens.read() else { return }
        isLoading = true
        defer { isLoading = false }
        do {
            let answer = try await StatusClient(base: base, token: token).fetch()
            // Changed or disconnected meanwhile: the answer is out of date.
            guard StatusClient.normalize(address) == base, !Task.isCancelled else { return }
            show(answer)
        } catch is CancellationError {
        } catch {
            guard StatusClient.normalize(address) == base, !Task.isCancelled else { return }
            self.error = error as? StatusError ?? .unreachable
        }
    }

    func show(_ answer: PanelStatus) {
        if notifies { Self.notify(StatusChanges(from: status, to: answer)) }
        (status, error, updatedAt) = (answer, nil, Date())
    }

    func fail(_ error: StatusError) {
        self.error = error
    }

    func restart(immediately: Bool = true) {
        timer?.cancel()
        guard isConfigured else { return }
        let seconds = interval * 60
        timer = Task { [weak self] in
            if immediately { await self?.refresh() }
            while !Task.isCancelled {
                try? await Task.sleep(for: .seconds(seconds))
                if Task.isCancelled { return }
                await self?.refresh()
            }
        }
    }

    /// Opens pages of the configured panel only, whatever the answer says.
    func open(_ url: URL) {
        guard Self.belongs(url, to: address) else { return }
        NSWorkspace.shared.open(url)
    }

    nonisolated static func belongs(_ url: URL, to address: String) -> Bool {
        guard let base = StatusClient.normalize(address) else { return false }
        return url.scheme == "https" && url.host() == base.host() && url.port == base.port
    }

    // Start at login -------------------------------------------------------

    var startsAtLogin: Bool { SMAppService.mainApp.status == .enabled }

    func setStartsAtLogin(_ on: Bool) {
        if on { try? SMAppService.mainApp.register() } else { try? SMAppService.mainApp.unregister() }
        objectWillChange.send()
    }

    // Notifications --------------------------------------------------------

    private static func notify(_ changes: StatusChanges) {
        for server in changes.newlyOffline { send("offline-" + server.id, String(localized: "Server offline"), server.name) }
        for server in changes.backOnline { send("offline-" + server.id, String(localized: "Server back online"), server.name) }
        for alert in changes.newAlerts { send(alert.id, "OWPanel", alert.title) }
    }

    private static func send(_ id: String, _ title: String, _ body: String) {
        let content = UNMutableNotificationContent()
        (content.title, content.body, content.sound) = (title, body, .default)
        UNUserNotificationCenter.current().add(UNNotificationRequest(identifier: id, content: content, trigger: nil))
    }
}
