import SwiftUI
import XCTest
@testable import OWPanelBar

final class OWPanelBarTests: XCTestCase {
    static func answer(state: String = "warning", offline: Bool = false, alerts: [String] = ["a1"]) -> Data {
        let alertList = alerts.map { #"{"id":"\#($0)","type":"certificate_expiring","title":"Zertifikat läuft ab","opened_at":"2026-12-30T09:12:00Z"}"# }.joined(separator: ",")
        return Data("""
        {"data":{"state":"\(state)","checked_at":"2026-12-30T12:00:00Z","new_field":1,
        "panel":{"version":"0.14.0","latest_version":"0.14.0","update_available":false,"url":"https://panel.example.com/dashboard"},
        "servers":[
        {"id":"s1","name":"panel.example.com","role":"gateway","state":"online","last_seen_at":"2026-12-30T11:59:40Z","booted_at":null,"reboot_required":false,
         "updates":{"pending":0,"security":0},"load":{"cpu_percent":12.3,"memory_percent":41,"disk_percent":58.2,"measured_at":"2026-12-30T11:59:40Z"},"panel_url":"https://panel.example.com/servers/s1"},
        {"id":"s2","name":"web1.example.com","role":"website","state":"\(offline ? "offline" : "online")","last_seen_at":"2026-12-30T11:40:00Z","booted_at":null,"reboot_required":true,
         "updates":{"pending":4,"security":1},"load":\(offline ? "null" : #"{"cpu_percent":null,"memory_percent":78,"disk_percent":93,"measured_at":"2026-12-30T11:59:40Z"}"#),"panel_url":"https://panel.example.com/servers/s2"}],
        "alerts":[\(alertList)]}}
        """.utf8)
    }

    func testDecodesTheAnswerOfThePanel() throws {
        let status = try PanelStatus.decode(Self.answer(offline: true))
        XCTAssertEqual(status.servers.map(\.name), ["panel.example.com", "web1.example.com"])
        XCTAssertEqual(status.servers[0].load?.diskPercent, 58.2)
        XCTAssertNil(status.servers[1].load)
        XCTAssertTrue(status.servers[1].isOffline)
        XCTAssertEqual(status.servers[1].updates?.security, 1)
        XCTAssertEqual(status.alerts.first?.title, "Zertifikat läuft ab")
    }

    func testOnlyHttpsAddressesAreAccepted() {
        XCTAssertEqual(StatusClient.normalize(" panel.example.com ")?.absoluteString, "https://panel.example.com")
        XCTAssertEqual(StatusClient.normalize("https://panel.example.com/dashboard?x=1")?.absoluteString, "https://panel.example.com")
        XCTAssertEqual(StatusClient.normalize("https://panel.example.com:8443")?.absoluteString, "https://panel.example.com:8443")
        for bad in ["", "http://panel.example.com", "ftp://x", "https://", "https://user:pw@panel.example.com"] {
            XCTAssertNil(StatusClient.normalize(bad), bad)
        }
    }

    func testOnlyPagesOfThePanelAreOpened() {
        let url = { (text: String) in URL(string: text)! }
        XCTAssertTrue(StatusStore.belongs(url("https://panel.example.com/servers/1"), to: "https://panel.example.com"))
        for bad in ["https://evil.example/", "http://panel.example.com/", "file:///etc/passwd", "https://panel.example.com:444/"] {
            XCTAssertFalse(StatusStore.belongs(url(bad), to: "https://panel.example.com"), bad)
        }
    }

    func testErrorsAreToldApart() {
        let body = { (code: String) in Data(#"{"error":{"code":"\#(code)","message":"x"}}"#.utf8) }
        XCTAssertEqual(StatusClient.error(status: 401, body: Data()), .unauthorized)
        XCTAssertEqual(StatusClient.error(status: 403, body: body("missing_ability")), .missingRight)
        XCTAssertEqual(StatusClient.error(status: 403, body: body("ip_not_allowed")), .addressNotAllowed)
        XCTAssertEqual(StatusClient.error(status: 404, body: body("not_found")), .panelTooOld)
        XCTAssertEqual(StatusClient.error(status: 302, body: Data()), .unexpected(302))
    }

    func testOnlyNewsIsNotified() throws {
        let calm = try PanelStatus.decode(Self.answer(alerts: []))
        let bad = try PanelStatus.decode(Self.answer(offline: true, alerts: ["a1"]))
        XCTAssertEqual(StatusChanges(from: nil, to: bad), StatusChanges(from: bad, to: bad))
        XCTAssertEqual(StatusChanges(from: calm, to: bad).newlyOffline.map(\.id), ["s2"])
        XCTAssertEqual(StatusChanges(from: calm, to: bad).newAlerts.map(\.id), ["a1"])
        XCTAssertEqual(StatusChanges(from: bad, to: calm).backOnline.map(\.id), ["s2"])
    }

    func testTheRequestCarriesTheTokenAndFollowsNoRedirect() async throws {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [FakePanel.self]
        let client = StatusClient(base: URL(string: "https://panel.example.com")!, token: "owp_test", session: URLSession(configuration: configuration))
        FakePanel.answer = (200, Self.answer(), nil)
        let status = try await client.fetch()
        XCTAssertEqual(status.servers.count, 2)
        XCTAssertEqual(FakePanel.requests.last?.url?.absoluteString, "https://panel.example.com/api/v1/status")
        XCTAssertEqual(FakePanel.requests.last?.value(forHTTPHeaderField: "Authorization"), "Bearer owp_test")

        FakePanel.requests = []
        FakePanel.answer = (302, Data(), "https://evil.example/")
        do { _ = try await client.fetch(); XCTFail("redirect followed") } catch {}
        XCTAssertFalse(FakePanel.requests.contains { $0.url?.host() == "evil.example" })
    }

    func testTheTokenSurvivesInTheKeychain() {
        let store = TokenStore(service: "org.owpanel.OWPanelBar.tests")
        defer { store.write(nil) }
        XCTAssertTrue(store.write("owp_first"))
        XCTAssertTrue(store.write("owp_second"))
        XCTAssertEqual(store.read(), "owp_second")
        XCTAssertTrue(store.write(nil))
        XCTAssertNil(store.read())
    }

    @MainActor
    func testWithoutAFreshAnswerTheStateIsUnknown() throws {
        let store = StatusStore(defaults: UserDefaults(suiteName: "tests-\(UUID())")!, polls: false)
        XCTAssertEqual(store.level, .unknown)
        store.show(try PanelStatus.decode(Self.answer(state: "critical", offline: true, alerts: ["a1", "a2"])))
        XCTAssertEqual(store.level, .critical)
        XCTAssertEqual(store.problemCount, 2)
        store.fail(.unreachable)
        XCTAssertEqual(store.level, .unknown)
        XCTAssertEqual(store.problemCount, 0)
    }

    /// Pictures for the review and the documentation.
    @MainActor
    func testPictures() throws {
        let store = StatusStore(defaults: UserDefaults(suiteName: "tests-\(UUID())")!, polls: false)
        try picture("setup", StatusView(store: store))
        try picture("settings", SettingsView(store: store))
        store.show(try PanelStatus.decode(Self.answer()))
        try picture("warning", StatusView(store: store))
        store.show(try PanelStatus.decode(Self.answer(state: "critical", offline: true)))
        try picture("critical", StatusView(store: store))
        let labels = HStack(spacing: 24) { ForEach([StatusLevel.ok, .warning, .critical, .unknown], id: \.self) { Image(nsImage: $0.menuBarImage) } }
        try picture("menubar", labels.padding())
    }

    @MainActor
    private func picture(_ name: String, _ view: some View) throws {
        let host = NSHostingView(rootView: view.background(Color(nsColor: .windowBackgroundColor)))
        let window = NSWindow(contentRect: NSRect(origin: .zero, size: host.fittingSize), styleMask: [.borderless], backing: .buffered, defer: false)
        window.isReleasedWhenClosed = false
        window.contentView = host
        window.orderFrontRegardless()
        RunLoop.main.run(until: Date().addingTimeInterval(0.5))
        host.layoutSubtreeIfNeeded()
        let bitmap = try XCTUnwrap(host.bitmapImageRepForCachingDisplay(in: host.bounds))
        host.cacheDisplay(in: host.bounds, to: bitmap)
        let attachment = XCTAttachment(data: try XCTUnwrap(bitmap.representation(using: .png, properties: [:])), uniformTypeIdentifier: "public.png")
        attachment.name = name
        attachment.lifetime = .keepAlways
        add(attachment)
        window.close()
    }
}

private final class FakePanel: URLProtocol {
    static var answer: (Int, Data, String?) = (200, Data(), nil)
    static var requests: [URLRequest] = []

    override class func canInit(with request: URLRequest) -> Bool { true }
    override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }
    override func stopLoading() {}

    override func startLoading() {
        Self.requests.append(request)
        let (status, data, location) = Self.answer
        let response = HTTPURLResponse(url: request.url!, statusCode: status, httpVersion: nil, headerFields: location.map { ["Location": $0] })!
        if let location { client?.urlProtocol(self, wasRedirectedTo: URLRequest(url: URL(string: location)!), redirectResponse: response) }
        client?.urlProtocol(self, didReceive: response, cacheStoragePolicy: .notAllowed)
        client?.urlProtocol(self, didLoad: data)
        client?.urlProtocolDidFinishLoading(self)
    }
}
