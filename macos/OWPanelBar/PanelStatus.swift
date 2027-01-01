import Foundation

/// Answer of GET /api/v1/status. Within v1 the panel only adds fields, so
/// unknown ones are ignored and unknown words are kept as text.
struct PanelStatus: Decodable, Equatable {
    struct Panel: Decodable, Equatable {
        let version: String
        let latestVersion: String?
        let updateAvailable: Bool
        let url: URL
    }

    struct Server: Decodable, Equatable, Identifiable {
        struct Updates: Decodable, Equatable {
            let pending: Int
            let security: Int
        }

        struct Load: Decodable, Equatable {
            let cpuPercent: Double?
            let memoryPercent: Double
            let diskPercent: Double
        }

        let id: String
        let name: String
        let role: String
        let state: String
        let lastSeenAt: Date?
        let rebootRequired: Bool
        let updates: Updates?
        let load: Load?
        let panelUrl: URL

        var isOffline: Bool { state == "offline" }
        var isOnline: Bool { state == "online" }
    }

    struct Alert: Decodable, Equatable, Identifiable {
        let id: String
        let type: String
        let title: String
        let openedAt: Date
    }

    let state: String
    let checkedAt: Date
    let panel: Panel
    let servers: [Server]
    let alerts: [Alert]

    private struct Envelope: Decodable {
        let data: PanelStatus
    }

    static func decode(_ data: Data) throws -> PanelStatus {
        let decoder = JSONDecoder()
        decoder.keyDecodingStrategy = .convertFromSnakeCase
        decoder.dateDecodingStrategy = .iso8601
        return try decoder.decode(Envelope.self, from: data).data
    }
}

/// What is new since the last answer and worth a notification.
struct StatusChanges: Equatable {
    var newlyOffline: [PanelStatus.Server] = []
    var backOnline: [PanelStatus.Server] = []
    var newAlerts: [PanelStatus.Alert] = []

    /// Nothing for the first answer: what is so at the start is seen in the
    /// menu bar.
    init(from old: PanelStatus?, to new: PanelStatus) {
        guard let old else { return }
        let offlineBefore = Set(old.servers.filter(\.isOffline).map(\.id))
        let alertsBefore = Set(old.alerts.map(\.id))
        newlyOffline = new.servers.filter { $0.isOffline && !offlineBefore.contains($0.id) }
        backOnline = new.servers.filter { $0.isOnline && offlineBefore.contains($0.id) }
        // The panel reports an offline server as an alert too, a bit later.
        newAlerts = new.alerts.filter { !alertsBefore.contains($0.id) && $0.type != "server_offline" }
    }
}
