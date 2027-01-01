import AppKit
import SwiftUI

enum StatusLevel: String {
    case ok, warning, critical
    /// Not set up, or no answer from the panel.
    case unknown

    var symbol: String {
        switch self {
        case .ok: "checkmark.circle"
        case .warning: "exclamationmark.triangle.fill"
        case .critical: "xmark.octagon.fill"
        case .unknown: "questionmark.circle"
        }
    }

    var color: Color {
        switch self {
        case .ok: .green
        case .warning: .orange
        case .critical: .red
        case .unknown: .secondary
        }
    }

    var title: String {
        switch self {
        case .ok: String(localized: "All good")
        case .warning: String(localized: "Needs attention")
        case .critical: String(localized: "Server offline")
        case .unknown: String(localized: "Status unknown")
        }
    }

    /// The menu bar draws SwiftUI symbols in one color only; a finished
    /// image keeps orange and red.
    var menuBarImage: NSImage {
        let size = NSImage.SymbolConfiguration(pointSize: 14, weight: .medium)
        let tint: NSColor? = switch self {
        case .warning: .systemOrange
        case .critical: .systemRed
        case .ok, .unknown: nil
        }
        let configuration = tint.map { size.applying(.init(paletteColors: self == .warning ? [.black, $0] : [.white, $0])) } ?? size
        let image = NSImage(systemSymbolName: symbol, accessibilityDescription: title)?.withSymbolConfiguration(configuration) ?? NSImage()
        image.isTemplate = tint == nil
        return image
    }
}
