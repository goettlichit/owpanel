#if DEBUG
import SwiftUI

/// Made-up servers for the previews in Xcode.
@MainActor
private func sample(offline: Bool) -> StatusStore {
    let store = StatusStore(defaults: UserDefaults(suiteName: "preview")!, polls: false)
    let web = offline
        ? #""state":"offline","load":null"#
        : #""state":"online","load":{"cpu_percent":34,"memory_percent":78,"disk_percent":93}"#
    let json = """
    {"data":{"state":"\(offline ? "critical" : "warning")","checked_at":"2026-12-30T12:00:00Z",
    "panel":{"version":"0.14.0","latest_version":"0.14.0","update_available":false,"url":"https://panel.example.com/dashboard"},
    "servers":[
    {"id":"1","name":"panel.example.com","role":"gateway","state":"online","last_seen_at":null,"reboot_required":false,"updates":{"pending":0,"security":0},
     "load":{"cpu_percent":12,"memory_percent":41,"disk_percent":58},"panel_url":"https://panel.example.com/servers/1"},
    {"id":"2","name":"web1.example.com","role":"website",\(web),"last_seen_at":"2026-12-30T11:40:00Z","reboot_required":true,"updates":{"pending":4,"security":1},"panel_url":"https://panel.example.com/servers/2"}],
    "alerts":[{"id":"a","type":"certificate_expiring","title":"Zertifikat läuft ab","opened_at":"2026-12-30T09:12:00Z"}]}}
    """
    if let status = try? PanelStatus.decode(Data(json.utf8)) { store.show(status) }
    return store
}

#Preview("Warning") { StatusView(store: sample(offline: false)) }
#Preview("Offline") { StatusView(store: sample(offline: true)) }
#Preview("Settings") { SettingsView(store: sample(offline: false)) }
#endif
