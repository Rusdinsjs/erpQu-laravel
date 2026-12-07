fn main() -> Result<(), Box<dyn std::error::Error>> {
    let manifest_dir = std::path::PathBuf::from(std::env::var("CARGO_MANIFEST_DIR")?);
    let proto_dir = manifest_dir
        .join("../../../contracts/proto")
        .canonicalize()?;
    println!("cargo:rerun-if-changed={}", proto_dir.display());

    tonic_build::configure()
        .build_server(true)
        .build_client(true)
        .compile_protos(
            &[
                proto_dir.join("common.proto"),
                proto_dir.join("stock_engine.proto"),
                proto_dir.join("gl_engine.proto"),
                proto_dir.join("matching_engine.proto"),
            ],
            &[&proto_dir],
        )?;
    Ok(())
}
