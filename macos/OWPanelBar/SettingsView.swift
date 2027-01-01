import SwiftUI

struct SettingsView: View {
    @ObservedObject var store: StatusStore
    @State private var address = ""
    @State private var token = ""
    @State private var isChecking = false
    @State private var error: StatusError?
    @State private var isSaved = false

    var body: some View {
        Form {
            Section {
                TextField("Address of the panel", text: $address, prompt: Text(verbatim: "https://panel.example.com"))
                    .autocorrectionDisabled()
                SecureField("API token", text: $token, prompt: Text(verbatim: store.hasToken ? "••••••••" : "owp_…"))
                HStack {
                    Button("Connect") { connect() }.keyboardShortcut(.defaultAction).disabled(address.isEmpty || isChecking)
                    if store.hasToken { Button("Disconnect", role: .destructive) { store.disconnect(); address = ""; isSaved = false } }
                    if isChecking { ProgressView().controlSize(.small) }
                    Spacer()
                    if isSaved { Label("Connected", systemImage: "checkmark.circle.fill").foregroundStyle(.green) }
                }
                if let error { Label(error.message, systemImage: "exclamationmark.triangle.fill").foregroundStyle(.red) }
            } header: {
                Text("Connection")
            } footer: {
                Text("Create the token in the panel under System → API, with only the right “Read the status of all servers”. It is kept in the keychain of this Mac.")
                    .font(.caption).foregroundStyle(.secondary)
            }
            Section("Behavior") {
                Picker("Refresh", selection: $store.interval) {
                    ForEach(StatusStore.intervals, id: \.self) { minutes in
                        Text(minutes == 1 ? String(localized: "every minute") : String(localized: "every \(minutes) minutes")).tag(minutes)
                    }
                }
                Toggle("Notify about offline servers and new alerts", isOn: $store.notifies)
                Toggle("Open at login", isOn: Binding(get: { store.startsAtLogin }, set: { store.setStartsAtLogin($0) }))
            }
        }
        .formStyle(.grouped)
        .frame(width: 460)
        .fixedSize(horizontal: false, vertical: true)
        .onAppear { address = store.address }
    }

    private func connect() {
        (isChecking, error, isSaved) = (true, nil, false)
        Task {
            error = await store.save(address: address, token: token)
            isChecking = false
            if error == nil { (token, address, isSaved) = ("", store.address, true) }
        }
    }
}
