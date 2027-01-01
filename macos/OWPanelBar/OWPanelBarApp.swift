import SwiftUI

/// Shows the state of all servers of an OWPanel in the menu bar (E-273).
/// Only reads GET /api/v1/status; everything else is done in the panel.
@main
struct OWPanelBarApp: App {
    @StateObject private var store = StatusStore()

    var body: some Scene {
        // Xcode starts the app a second time for its previews; that copy must
        // not put another symbol into the menu bar.
        MenuBarExtra(isInserted: .constant(!StatusStore.isPreview)) {
            StatusView(store: store)
        } label: {
            MenuBarLabel(store: store)
        }
        .menuBarExtraStyle(.window)

        Settings {
            SettingsView(store: store)
        }
    }
}

/// The symbol differs by shape and not only by color. While all is well it
/// takes the color of the menu bar.
struct MenuBarLabel: View {
    @ObservedObject var store: StatusStore

    var body: some View {
        HStack(spacing: 3) {
            Image(nsImage: store.level.menuBarImage)
            if store.problemCount > 0 {
                Text(verbatim: "\(store.problemCount)")
            }
        }
        .accessibilityLabel(Text("OWPanel: \(store.level.title)"))
    }
}
