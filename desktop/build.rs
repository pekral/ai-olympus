fn main() {
    println!("cargo:rerun-if-changed=assets/cockpit.ico");
    #[cfg(windows)]
    winresource::WindowsResource::new()
        .set_icon("assets/cockpit.ico")
        .compile()
        .expect("Embed Cockpit icon");
}
