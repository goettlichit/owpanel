import Foundation

enum StatusError: Error, Equatable {
    case invalidAddress
    case unauthorized
    case missingRight
    case addressNotAllowed
    case panelTooOld
    case rateLimited
    case unreachable
    case unexpected(Int)

    var message: String {
        switch self {
        case .invalidAddress: String(localized: "The address must start with https://.")
        case .unauthorized: String(localized: "The token is not valid or has expired.")
        case .missingRight: String(localized: "The token lacks the right “Read the status of all servers”.")
        case .addressNotAllowed: String(localized: "The token does not allow the address of this Mac.")
        case .panelTooOld: String(localized: "This panel does not offer the status yet. Update OWPanel first.")
        case .rateLimited: String(localized: "Too many requests. The app tries again later.")
        case .unreachable: String(localized: "The panel cannot be reached.")
        case .unexpected(let status): String(localized: "The panel answers with HTTP \(status).")
        }
    }
}

/// Asks the panel. The token only goes to the address that was entered:
/// HTTPS only, and redirects are not followed.
struct StatusClient {
    let base: URL
    let token: String
    var session: URLSession = .statusSession

    /// "panel.example.com" and "https://panel.example.com/dashboard" both
    /// mean the panel at https://panel.example.com.
    static func normalize(_ input: String) -> URL? {
        let text = input.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !text.isEmpty else { return nil }
        guard let parts = URLComponents(string: text.contains("://") ? text : "https://" + text),
              parts.scheme?.lowercased() == "https", let host = parts.host, !host.isEmpty,
              parts.user == nil, parts.password == nil
        else { return nil }
        var url = URLComponents()
        url.scheme = "https"
        url.host = host
        url.port = parts.port
        return url.url
    }

    func fetch() async throws -> PanelStatus {
        var request = URLRequest(url: base.appending(path: "api/v1/status"))
        request.setValue("Bearer " + token, forHTTPHeaderField: "Authorization")
        request.setValue("application/json", forHTTPHeaderField: "Accept")
        request.setValue(Locale.preferredLanguages.first ?? "en", forHTTPHeaderField: "Accept-Language")

        let data: Data
        let response: URLResponse
        do {
            (data, response) = try await session.data(for: request, delegate: NoRedirects())
        } catch is CancellationError {
            throw CancellationError()
        } catch {
            throw StatusError.unreachable
        }
        let status = (response as? HTTPURLResponse)?.statusCode ?? 0
        guard status == 200 else { throw Self.error(status: status, body: data) }
        do {
            return try PanelStatus.decode(data)
        } catch {
            throw StatusError.unexpected(status)
        }
    }

    static func error(status: Int, body: Data) -> StatusError {
        struct Answer: Decodable {
            struct Detail: Decodable { let code: String }
            let error: Detail
        }
        let code = (try? JSONDecoder().decode(Answer.self, from: body))?.error.code
        switch (status, code) {
        case (401, _): return .unauthorized
        case (403, "ip_not_allowed"): return .addressNotAllowed
        case (403, "missing_ability"): return .missingRight
        case (404, _): return .panelTooOld
        case (429, _): return .rateLimited
        default: return .unexpected(status)
        }
    }
}

private final class NoRedirects: NSObject, URLSessionTaskDelegate {
    func urlSession(_ session: URLSession, task: URLSessionTask, willPerformHTTPRedirection response: HTTPURLResponse,
                    newRequest request: URLRequest, completionHandler: @escaping (URLRequest?) -> Void) {
        completionHandler(nil)
    }
}

extension URLSession {
    /// No cache and no cookies on disk.
    static let statusSession: URLSession = {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.timeoutIntervalForRequest = 15
        configuration.timeoutIntervalForResource = 30
        configuration.requestCachePolicy = .reloadIgnoringLocalCacheData
        return URLSession(configuration: configuration)
    }()
}
