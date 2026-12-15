/**
 * Declaraciones mínimas de WebUSB (WICG, https://wicg.github.io/webusb/) que usa el
 * kiosco. TypeScript no las incluye en lib.dom.
 */
export {};

declare global {
    interface USBDeviceFilter {
        vendorId?: number;
        productId?: number;
        classCode?: number;
    }

    interface USBControlTransferParameters {
        requestType: 'standard' | 'class' | 'vendor';
        recipient: 'device' | 'interface' | 'endpoint' | 'other';
        request: number;
        value: number;
        index: number;
    }

    interface USBInTransferResult {
        data?: DataView;
        status: 'ok' | 'stall' | 'babble';
    }

    interface USBOutTransferResult {
        bytesWritten: number;
        status: 'ok' | 'stall';
    }

    interface USBAlternateInterface {
        interfaceClass: number;
        interfaceSubclass: number;
        interfaceProtocol: number;
    }

    interface USBInterface {
        interfaceNumber: number;
        alternate: USBAlternateInterface;
        claimed: boolean;
    }

    interface USBConfiguration {
        configurationValue: number;
        interfaces: USBInterface[];
    }

    interface USBDevice {
        vendorId: number;
        productId: number;
        productName?: string;
        manufacturerName?: string;
        serialNumber?: string;
        deviceVersionMajor: number;
        deviceVersionMinor: number;
        deviceVersionSubminor: number;
        opened: boolean;
        configuration: USBConfiguration | null;
        open(): Promise<void>;
        close(): Promise<void>;
        selectConfiguration(value: number): Promise<void>;
        claimInterface(n: number): Promise<void>;
        releaseInterface(n: number): Promise<void>;
        reset(): Promise<void>;
        controlTransferIn(
            setup: USBControlTransferParameters,
            length: number,
        ): Promise<USBInTransferResult>;
        controlTransferOut(
            setup: USBControlTransferParameters,
            data?: BufferSource,
        ): Promise<USBOutTransferResult>;
        transferIn(
            endpointNumber: number,
            length: number,
        ): Promise<USBInTransferResult>;
    }

    interface USBConnectionEvent extends Event {
        device: USBDevice;
    }

    interface USB extends EventTarget {
        getDevices(): Promise<USBDevice[]>;
        requestDevice(options: {
            filters: USBDeviceFilter[];
        }): Promise<USBDevice>;
    }

    interface Navigator {
        readonly usb?: USB;
    }
}
