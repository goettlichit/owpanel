import SwiftUI

/// The window under the menu bar symbol.
struct StatusView: View {
    @ObservedObject var store: StatusStore
    @Environment(\.openSettings) private var openSettings

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            header.padding(12)
            Divider()
            if !store.isConfigured && store.status == nil {
                setUp.padding(12)
            } else {
                if let error = store.error {
                    Label(error.message, systemImage: "wifi.exclamationmark").font(.callout).foregroundStyle(.orange).padding(12)
                    Divider()
                }
                if let status = store.status { content(status) } else if store.error == nil {
                    ProgressView().frame(maxWidth: .infinity).padding(24)
                }
            }
            Divider()
            footer.padding(.horizontal, 12).padding(.vertical, 8)
        }
        .frame(width: 340)
    }

    private var header: some View {
        HStack(spacing: 8) {
            Image(systemName: store.level.symbol).foregroundStyle(store.level.color).font(.title2)
            VStack(alignment: .leading, spacing: 1) {
                Text(store.level.title).font(.headline)
                if let updated = store.updatedAt {
                    Text("Updated at \(updated.formatted(date: .omitted, time: .shortened))").font(.caption).foregroundStyle(.secondary)
                }
            }
            Spacer()
            Button { Task { await store.refresh() } } label: { Image(systemName: "arrow.clockwise") }
                .buttonStyle(.borderless).disabled(store.isLoading || !store.isConfigured)
                .help(Text("Refresh now")).accessibilityLabel(Text("Refresh now"))
        }
    }

    private var setUp: some View {
        VStack(alignment: .leading, spacing: 8) {
            Text("Connect the app with your panel first. You need its address and an API token with the right “Read the status of all servers”.")
                .fixedSize(horizontal: false, vertical: true)
            Button("Open settings …") { showSettings() }.buttonStyle(.borderedProminent)
        }
    }

    @ViewBuilder
    private func content(_ status: PanelStatus) -> some View {
        let list = VStack(alignment: .leading, spacing: 0) {
            if !status.alerts.isEmpty {
                VStack(alignment: .leading, spacing: 6) {
                    Text("Open alerts").font(.caption).foregroundStyle(.secondary)
                    ForEach(status.alerts) { alert in
                        HStack(alignment: .firstTextBaseline) {
                            Label(alert.title, systemImage: "exclamationmark.triangle.fill").foregroundStyle(.primary, .orange)
                            Spacer()
                            Text(alert.openedAt.formatted(.relative(presentation: .numeric, unitsStyle: .narrow))).font(.caption).foregroundStyle(.secondary)
                        }
                    }
                }
                .padding(12)
                Divider()
            }
            ForEach(status.servers) { server in
                Button { store.open(server.panelUrl) } label: { ServerRow(server: server) }.buttonStyle(.plain)
                if server.id != status.servers.last?.id { Divider().padding(.leading, 12) }
            }
            if status.servers.isEmpty { Text("No servers yet.").foregroundStyle(.secondary).padding(12) }
        }
        // Many servers scroll, few keep the window small.
        if status.servers.count + status.alerts.count > 8 { ScrollView { list }.frame(height: 440) } else { list }
    }

    private var footer: some View {
        HStack {
            if let panel = store.status?.panel {
                Button("Open panel") { store.open(panel.url) }
                if panel.updateAvailable, let latest = panel.latestVersion {
                    Text("Version \(latest) available").font(.caption).foregroundStyle(.blue)
                } else {
                    Text(verbatim: panel.version).font(.caption).foregroundStyle(.secondary)
                }
            }
            Spacer()
            Button { showSettings() } label: { Image(systemName: "gearshape") }
                .buttonStyle(.borderless).help(Text("Settings")).accessibilityLabel(Text("Settings"))
            Button { NSApp.terminate(nil) } label: { Image(systemName: "power") }
                .buttonStyle(.borderless).help(Text("Quit")).accessibilityLabel(Text("Quit"))
        }
    }

    /// An app without a Dock icon has to come to the front itself.
    private func showSettings() {
        NSApp.activate(ignoringOtherApps: true)
        openSettings()
    }
}

struct ServerRow: View {
    let server: PanelStatus.Server

    var body: some View {
        VStack(alignment: .leading, spacing: 6) {
            HStack {
                Image(systemName: symbol).foregroundStyle(color).accessibilityLabel(Text(stateTitle))
                Text(verbatim: server.name).fontWeight(.medium).lineLimit(1).truncationMode(.middle)
                Spacer()
                Text(roleTitle).font(.caption).foregroundStyle(.secondary)
            }
            if let load = server.load {
                HStack(spacing: 12) {
                    if let cpu = load.cpuPercent { LoadBar(title: "CPU", percent: cpu) }
                    LoadBar(title: "RAM", percent: load.memoryPercent)
                    LoadBar(title: String(localized: "Disk"), percent: load.diskPercent)
                }
            } else if server.isOffline, let seen = server.lastSeenAt {
                Text("Last seen \(seen.formatted(date: .abbreviated, time: .shortened))").font(.caption).foregroundStyle(.red)
            }
            if !notes.isEmpty { Text(notes.joined(separator: " · ")).font(.caption).foregroundStyle(.orange) }
        }
        .padding(12)
        .contentShape(Rectangle())
        .help(Text("Open in the panel"))
    }

    private var notes: [String] {
        var notes: [String] = []
        if server.rebootRequired { notes.append(String(localized: "Restart needed")) }
        if let updates = server.updates, updates.security > 0 { notes.append(String(localized: "Security updates: \(updates.security)")) }
        else if let updates = server.updates, updates.pending > 0 { notes.append(String(localized: "Updates: \(updates.pending)")) }
        return notes
    }

    private var symbol: String { server.isOnline ? "circle.fill" : server.isOffline ? "xmark.octagon.fill" : "questionmark.circle" }
    private var color: Color { server.isOnline ? .green : server.isOffline ? .red : .secondary }
    private var stateTitle: String {
        server.isOnline ? String(localized: "online") : server.isOffline ? String(localized: "offline") : String(localized: "not checked yet")
    }

    private var roleTitle: String {
        switch server.role {
        case "gateway": String(localized: "Panel")
        case "website": String(localized: "Websites")
        case "application": String(localized: "Apps")
        case "observed": String(localized: "Observed")
        default: server.role
        }
    }
}

struct LoadBar: View {
    let title: String
    let percent: Double

    var body: some View {
        VStack(alignment: .leading, spacing: 2) {
            HStack(spacing: 4) {
                Text(verbatim: title).foregroundStyle(.secondary)
                Spacer(minLength: 0)
                Text((percent / 100).formatted(.percent.precision(.fractionLength(0)))).monospacedDigit()
            }
            .font(.caption2)
            GeometryReader { area in
                ZStack(alignment: .leading) {
                    Capsule().fill(.quaternary)
                    Capsule().fill(color).frame(width: area.size.width * min(max(percent, 0), 100) / 100)
                }
            }
            .frame(height: 4)
        }
        .accessibilityElement(children: .combine)
    }

    private var color: Color { percent >= 90 ? .red : percent >= 75 ? .orange : .accentColor }
}
